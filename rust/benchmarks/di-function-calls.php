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

if ('rust' === $mode && (!function_exists('symfony_rust_function_configurator') || !function_exists('symfony_rust_instance_statement'))) {
    throw new LogicException('Function helpers are missing.');
}

function make_catalog_item(int $id): stdClass
{
    return (object) ['id' => $id];
}

function prepare_catalog_item(stdClass $item): void
{
    $item->ready = true;
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$cases = [
    'plain' => ['make_page', [], 'return ', 'instance'],
    'qualified' => ['\Shop\make_page', [8], '', 'page'],
    'relative' => ['Shop\build', [3, 5], 'return ((', 'cart'],
    'binary' => ["Shop\\f\xff", ['text'], '0', "v\xff"],
    'scalar' => ['strval', [27], 'return ', 'result'],
    'mixed' => ['build', [null, false, -3.5, \PHP_INT_MIN], 'return ', 'item'],
    'named' => ['render_page', ['id' => 14, 'title' => 'item'], '$page = ', 'order'],
    'nested' => ['collect', [['sku' => 'a', 'qty' => [1, 2]]], 'return ', 'line'],
    'many' => ['Shop\Catalog\items', range(0, 31), 'return ', 'items'],
    'prefix' => ['build_page', [], str_repeat('($cart ?? ', 32), str_repeat('page', 32)],
    'long' => ['Shop\\'.str_repeat('Service', 64), [7], 'return ', 'local'],
    'variable' => ['format_item', [new Variable('line')], 'return ', 'line'],
];
$measure = (function (Definition $definition, string $prefix, string $variable, bool $factory, int $count): array {
    $start = hrtime(true);
    if ($factory) {
        for ($i = 0; $i < $count; ++$i) {
            $code = $this->addNewInstance($definition, $prefix);
        }
    } else {
        for ($i = 0; $i < $count; ++$i) {
            $code = $this->addServiceConfigurator($definition, $variable);
        }
    }

    return [(hrtime(true) - $start) / $count, $code];
})->bindTo($dumper, PhpDumper::class);
$results = [];
foreach ([true, false] as $factory) {
    foreach ($cases as $kind => [$name, $arguments, $prefix, $variable]) {
        $definition = (new Definition('Shop\Page', $arguments))->setFactory($name)->setConfigurator($name);
        [, $expected] = $measure($definition, $prefix, $variable, $factory, 4);
        [$results[($factory ? 'factory ' : 'configure ').$kind], $code] = $measure($definition, $prefix, $variable, $factory, $iterations);
        $start = $factory ? $prefix.'\\'.ltrim($name, '\\').'(' : '        '.$name.'($'.$variable.');';
        if ($code !== $expected || !str_starts_with($code, $start)) {
            throw new LogicException('Unexpected call for '.$kind);
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $service = $builder->register('catalog.item.'.$i, stdClass::class)
            ->setFactory('make_catalog_item')->setArguments([$i])->setPublic(true);
        if (0 === $i % 2) {
            $service->setConfigurator('prepare_catalog_item');
        }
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
            if ($expected !== $actual || $size !== substr_count(serialize($actual), '\make_catalog_item(') || intdiv($size, 2) !== substr_count(serialize($actual), 'prepare_catalog_item(')) {
                throw new LogicException('Unexpected factory output.');
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
