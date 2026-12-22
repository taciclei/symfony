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
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Variable;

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

if ('rust' === $mode && (!function_exists('symfony_rust_relative_path') || !function_exists('symfony_rust_directory_plan'))) {
    throw new LogicException('Missing directory functions.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$set = static function (PhpDumper $dumper, string $property, mixed $value): void {
    (new ReflectionProperty($dumper, $property))->setValue($dumper, $value);
};
$set($dumper, 'targetDirRegex', '#(^|file://|[:;, \|\r\n])/srv(/shop(/cache)?)?#');
$set($dumper, 'targetDirMaxMatches', 2);
$set($dumper, 'asFiles', false);
$paths = [
    'class' => 'Shop\Page',
    'plain' => 'label',
    'outside' => '/var/tmp/catalog',
    'exact' => '/srv/shop/cache',
    'parent' => '/srv/shop',
    'root' => '/srv',
    'file' => '/srv/shop/cache/item.php',
    'uri' => 'file:///srv/shop/cache/config.php',
    'list' => 'assets:/srv/shop/data.json',
    'sibling' => '/srv/shop/other/item.php',
    'prefix' => 'a/b:/srv/shop/cache',
    'binary' => "a\xff;/srv/shop/cache/raw\0b",
];
$measure = (function (string $path, int $count): array {
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $code = $this->export($path);
    }

    return [(hrtime(true) - $start) / $count, $code];
})->bindTo($dumper, PhpDumper::class);
$results = [];
foreach ($paths as $kind => $path) {
    [, $expected] = $measure($path, 4);
    [$results['path '.$kind], $code] = $measure($path, $iterations);
    if ($code !== $expected || '' === $code) {
        throw new LogicException('Unexpected path expression for '.$kind);
    }
}

$generate = (function (Definition $definition, string $prefix, int $count): array {
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $code = $this->addNewInstance($definition, $prefix);
    }

    return [(hrtime(true) - $start) / $count, $code];
})->bindTo($dumper, PhpDumper::class);

$cases = [
    'plain' => [new Definition('Shop\Page'), 'return '],
    'inline' => [new Definition('Shop\Page'), ''],
    'nested' => [new Definition('Shop\Page', [[3, 7], ['page' => true]]), 'return (('],
    'scalars' => [new Definition('Shop\Page', [null, false, -42, 3.5, \PHP_INT_MIN]), 'return '],
    'named' => [new Definition('Shop\Page', ['index' => 1, 'page' => 'hello', 'active' => true]), 'return '],
    'strings' => [new Definition('Shop\Page', ["a\\'b", "\0\na", "\xff"]), '$result = '],
    'empty factory' => [(new Definition('Shop\Page'))->setFactory(['Shop\Catalog', 'load']), 'return '],
    'static' => [(new Definition('Shop\Page', [1, 'title']))->setFactory(['Shop\Catalog', 'load']), 'return '],
    'named factory' => [(new Definition('Shop\Page', ['sku' => 'item', 'price' => 2.75]))->setFactory(['Shop\Catalog', 'create']), '$instance = '],
    'wide' => [new Definition('Shop\Page', range(0, 31)), 'return '],
    'prefix' => [new Definition('Shop\Page'), str_repeat('($cart ?? ', 32)],
    'variable' => [new Definition('Shop\Page', [new Variable('line')]), 'return '],
];
foreach ($cases as $kind => [$definition, $prefix]) {
    [, $expected] = $generate($definition, $prefix, 1);
    [$results['statement '.$kind], $code] = $generate($definition, $prefix, $iterations);
    $target = $definition->getFactory() ? '\Shop\Catalog::' : 'new \Shop\Page(';
    if ($code !== $expected || !str_starts_with($code, $prefix.$target) || ('' !== $prefix) !== str_ends_with($code, ";\n")) {
        throw new LogicException('Unexpected instance statement for '.$kind);
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $id = 'catalog.item.'.$i;
        $service = match ($i % 4) {
            0 => $builder->register($id, '\\'.stdClass::class),
            1 => $builder->register($id, Parameter::class)->setArguments(['item.name']),
            2 => $builder->register($id, DateTimeImmutable::class)->setFactory([DateTimeImmutable::class, 'createFromFormat'])->setArguments(['Y-m-d', '2025-01-01']),
            3 => $builder->register($id, '\\'.Parameter::class)->setArguments(['item.price']),
        };
        $service->setPublic(true);
    }
    $builder->compile();
    foreach ([false, true] as $directoryAware) {
        foreach (['single', 'split'] as $layout) {
            $options = ['class' => 'CatalogCache', 'build_time' => 1234567890, 'file' => $directoryAware ? __FILE__ : null, 'as_files' => 'split' === $layout, 'inline_factories' => false];
            $expected = (new PhpDumper($builder))->dump($options);
            $count = max(3, intdiv($iterations, 4 * $size));
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = (new PhpDumper($builder))->dump($options);
            }
            $results[($directoryAware ? 'relative' : 'construction').' dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
            if ($expected !== $actual || !str_contains(serialize($actual), '::createFromFormat(')) {
                throw new LogicException('Unexpected factory output.');
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
