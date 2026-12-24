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
use Symfony\Component\DependencyInjection\Definition;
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

final class Catalog
{
}

$results = [];
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$service = new ReflectionMethod($dumper, 'addService');
$files = new ReflectionProperty($dumper, 'asFiles');
$definition = (new Definition())->setPublic(true)->setAutowired(true)->addError('Unavailable');
foreach (['single', 'split'] as $layout) {
    $files->setValue($dumper, 'split' === $layout);
    foreach (['class' => '\\Catalog', 'parameter' => '%app.catalog%', 'long' => 'App\Store\Catalog\ReadModel\CatalogView'] as $case => $class) {
        $definition->setClass($class);
        $id = 'class' === $case ? 'shop.catalog' : 'shop.*/'.$case;
        $expected = $service->invoke($dumper, $id, $definition);
        $type = 'parameter' === $case ? 'object A %app.catalog% instance' : '\\'.ltrim($class, '\\');
        if (('split' === $layout) !== (null !== $expected[0])
            || !str_contains($expected[1], '@return '.$type)
            || !str_contains($expected[1], 'shared autowired service.')
            || !str_contains($expected[1], 'throw new RuntimeException(\'Unavailable\');')
        ) {
            throw new LogicException('Invalid service header for '.$case);
        }
        $count = max(256, $iterations);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = $service->invoke($dumper, $id, $definition);
        }
        $results['header '.$layout.' '.$case] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable service header for '.$case);
        }
    }
}

foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $service = $builder->register('shop.item.'.$i, Catalog::class)->setPublic(true);
        if (2 === $i % 4) {
            $service->addTag('container.hot_path');
        }
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false, 'build_time' => 1234567890];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        $split = 'split' === $layout ? $size - intdiv($size, 4) : 0;
        if ($size !== substr_count($code, "Gets the public 'shop.item.")
            || $split !== substr_count($code, 'public static function do($container, $lazyLoad = true)')
        ) {
            throw new LogicException('Unexpected service header count.');
        }
        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['header '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable service dump for '.$layout);
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
