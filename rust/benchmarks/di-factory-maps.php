<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Container::class, ContainerBuilder::class, PhpDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    $definitions = [];
    for ($i = 0; $i < $size; ++$i) {
        $id = 'app.public.item.'.$i;
        $definition = $builder->register($id, stdClass::class)->setPublic(true);
        if (0 === $i % 3) {
            $definition->addTag('fast');
        }
        $definitions[$id] = $definition;
    }
    $builder->compile();
    $dumper = new PhpDumper($builder);
    $props = [];
    foreach (['sortedDefinitions' => $definitions, 'asFiles' => false, 'inlineFactories' => false, 'hotPathTag' => 'fast', 'usedMethodNames' => [], 'serviceIdToMethodNameMap' => []] as $name => $value) {
        $props[$name] = new ReflectionProperty($dumper, $name);
        $props[$name]->setValue($dumper, $value);
    }
    $methods = new ReflectionMethod($dumper, 'addMethodMap');
    $files = new ReflectionMethod($dumper, 'addFileMap');
    foreach (['single', 'split'] as $layout) {
        $split = 'split' === $layout;
        $props['asFiles']->setValue($dumper, $split);
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'hot_path_tag' => 'fast', 'as_files' => $split, 'inline_factories' => false];
        $props['usedMethodNames']->setValue($dumper, []);
        $props['serviceIdToMethodNameMap']->setValue($dumper, []);
        $maps = $methods->invoke($dumper).($split ? $files->invoke($dumper) : '');
        $dump = (new PhpDumper($builder))->dump($options);
        $code = is_array($dump) ? implode('', $dump) : $dump;
        foreach ($definitions as $id => $definition) {
            $row = "'".$id."' => 'get".Container::camelize($id)."Service'";
            if (!str_contains($maps, $row) || !str_contains($code, $row)) {
                throw new LogicException('Missing factory for '.$id);
            }
        }
        foreach (['build', 'repeat', 'dump'] as $case) {
            $count = 'dump' === $case ? max(2, intdiv($iterations, max(8, $size))) : max(8, intdiv(4 * $iterations, $size));
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                if ('dump' === $case) {
                    $found = (new PhpDumper($builder))->dump($options);
                    continue;
                }
                if ('build' === $case) {
                    $props['usedMethodNames']->setValue($dumper, []);
                    $props['serviceIdToMethodNameMap']->setValue($dumper, []);
                }
                $found = $methods->invoke($dumper).($split ? $files->invoke($dumper) : '');
            }
            $results['factories '.$case.' '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
            if ($found !== ('dump' === $case ? $dump : $maps)) {
                throw new LogicException('Unstable factory output for '.$case);
            }
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
