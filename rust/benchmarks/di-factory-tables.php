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
    $builder->register('shop.context', stdClass::class)->setSynthetic(true)->setPublic(true);
    for ($i = 0; $i < $size; ++$i) {
        $id = 'Shop\Item'.$i;
        $definition = $builder->register($id, stdClass::class)->setPublic(true);
        if (1 === $i % 3) {
            $definition->addTag('fast');
        }
    }
    $builder->setAlias('Legacy\Item0', 'Shop\Item0')->setPublic(true)->setDeprecated('shop', '1', '');
    $builder->compile();
    $definitions = $builder->getDefinitions();
    ksort($definitions);
    $dumper = new PhpDumper($builder);
    $startClass = new ReflectionMethod($dumper, 'startClass');
    $used = new ReflectionProperty($dumper, 'usedMethodNames');
    $names = new ReflectionProperty($dumper, 'serviceIdToMethodNameMap');
    foreach (['single', 'split'] as $layout) {
        $split = 'split' === $layout;
        $options = ['class' => 'CachedShop', 'build_time' => 1234567890, 'as_files' => $split, 'inline_factories' => false, 'inline_class_loader' => false, 'hot_path_tag' => 'fast'];
        $dump = $dumper->dump($options);
        (new ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, $definitions);
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, $split);
        $used->setValue($dumper, []);
        $names->setValue($dumper, []);
        $expected = $startClass->invoke($dumper, 'CachedShop', 'Container', false);
        $reserved = $names->getValue($dumper);
        if ($size + 1 !== count($reserved)
            || ($split ? 'getItem02Service' : 'getItem0Service') !== $reserved['Shop\Item0']
            || ($split ? 'getItem0Service' : 'getItem02Service') !== $reserved['Legacy\Item0']
            || !str_contains($expected, "'shop.context' => true,")
            || $split !== str_contains($expected, '$this->fileMap = [')
        ) {
            throw new LogicException('Unexpected constructor tables for '.$layout);
        }

        foreach (['build', 'repeat', 'dump'] as $case) {
            $count = 'dump' === $case ? max(3, intdiv($iterations, 4 * $size)) : max(8, intdiv($iterations, $size));
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                if ('dump' === $case) {
                    $found = (new PhpDumper($builder))->dump($options);
                    continue;
                }
                if ('build' === $case) {
                    $used->setValue($dumper, []);
                    $names->setValue($dumper, []);
                }
                $found = $startClass->invoke($dumper, 'CachedShop', 'Container', false);
            }
            $results['tables '.$case.' '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
            if (('dump' === $case ? $dump : $expected) !== $found || $reserved !== $names->getValue($dumper)) {
                throw new LogicException('Unstable constructor for '.$case);
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
