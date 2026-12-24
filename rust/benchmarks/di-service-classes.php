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

if ('rust' === $mode && !function_exists('symfony_rust_service_class')) {
    throw new LogicException('Missing service class preparation.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$service = (new Definition())->setPublic(true);
(new ReflectionProperty($builder, 'definitions'))->setValue($builder, ['cart' => $service]);
$generate = (function (Definition $service, array $names, int $count): array {
    $size = count($names);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $service->setClass($names[$i % $size]);
        $code = $this->addServiceInstance('cart', $service, true);
    }

    return [(hrtime(true) - $start) / $count, $code, $this->exportedVariables];
})->bindTo($dumper, PhpDumper::class);

$results = [];
foreach ([
    'short' => ['Cart'],
    'qualified' => ['Shop\Catalog\Cart'],
    'root' => ['\Shop\Cart'],
    'binary' => ["Shop\\\xffCart"],
    'long' => ['Shop\\'.str_repeat('Catalog\\', 6).'Cart'],
    'mixed' => ['Cart', 'Shop\Catalog\Cart', '\Shop\Cart', "Shop\\\xffCart"],
    'new' => array_map(static fn (int $i) => 'App\Cart'.$i, range(0, $iterations - 1)),
    'new qualified' => array_map(static fn (int $i) => 'App\Shop\Application\Catalog\Product\Item'.$i, range(0, $iterations - 1)),
] as $label => $names) {
    if (!str_starts_with($label, 'new')) {
        $generate($service, $names, count($names));
    }
    [$results['class '.$label], $code, $exports] = $generate($service, $names, $iterations);
    $name = $names[($iterations - 1) % count($names)];
    if ("        return \$container->services['cart'] = new \\".ltrim($name, '\\')."();\n" !== $code) {
        throw new LogicException('Unexpected service code for '.$label);
    }
    foreach ($names as $name) {
        if (var_export($name, true) !== $exports[$name]) {
            throw new LogicException('Unexpected service literal.');
        }
    }
    unset($exports);
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    $classes = [ArrayObject::class, stdClass::class, Definition::class, SplObjectStorage::class];
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('item.'.$i, $classes[$i % 4])->setPublic(true);
    }
    $builder->compile();
    foreach ([false, true] as $relative) {
        foreach (['single', 'split'] as $layout) {
            $options = ['class' => 'ItemContainer', 'file' => $relative ? __FILE__ : null, 'build_time' => 1234567890, 'as_files' => 'split' === $layout, 'inline_factories' => false];
            $expected = (new PhpDumper($builder))->dump($options);
            $count = max(3, intdiv($iterations, 4 * $size));
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = (new PhpDumper($builder))->dump($options);
            }
            $results[($relative ? 'relative' : 'class').' dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
            if ($actual !== $expected || intdiv($size, 4) !== substr_count(serialize($actual), 'new \ArrayObject()')) {
                throw new LogicException('Unexpected service class output.');
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
