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
use Symfony\Component\DependencyInjection\Reference;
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

if ('rust' === $mode && !function_exists('symfony_rust_instance_statement')) {
    throw new LogicException('Statement helper is missing.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$cases = [
    'empty' => [[], 'return ', ''],
    'integer' => [[7], 'return ', '7'],
    'named' => [['key' => 7], 'return ', 'key: 7'],
    'nested' => [[['sku' => 7, 'qty' => [1, 2]]], 'return ((', "['sku' => 7, 'qty' => [1, 2]]"],
    'variable' => [[new Variable('page')], '', '$page'],
    'minimum' => [[\PHP_INT_MIN], '0', '-9223372036854775807-1'],
    'binary' => [["p\xff"], '', "'p\xff'"],
    'boolean' => [[true], '$v = ', 'true'],
    'several' => [[null, 'shop', false], 'return ', "NULL, 'shop', false"],
    'many' => [range(1, 32), 'return ', implode(', ', range(1, 32))],
    'prefix' => [[false], str_repeat('($x ?? ', 32), 'false'],
    'pair' => [[], 'return ', '...'],
];

$measure = (function (Definition $definition, string $prefix, int $count): array {
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $code = $this->addNewInstance($definition, $prefix);
    }

    return [(hrtime(true) - $start) / $count, $code];
})->bindTo($dumper, PhpDumper::class);
$results = [];
foreach (['variable' => new Variable('reader'), 'service' => new Reference('service_container')] as $family => $target) {
    $call = 'variable' === $family ? "[\$reader, 'read']" : '$container->read';
    foreach ($cases as $kind => [$arguments, $prefix, $parameters]) {
        $definition = 'pair' === $kind
            ? (new Definition(Closure::class, [[$target, 'read']]))->setFactory([Closure::class, 'fromCallable'])
            : (new Definition('Shop\Page', $arguments))->setFactory([$target, 'read']);
        [, $expected] = $measure($definition, $prefix, 4);
        [$results[$family.' '.$kind], $code] = $measure($definition, $prefix, $iterations);
        if ($code !== $expected || !str_starts_with($code, $prefix.$call.'('.$parameters.')')) {
            throw new LogicException('Unexpected expression for '.$family.' '.$kind);
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    $builder->register('catalog.provider', ArrayObject::class)->setPublic(true);
    for ($i = 0; $i < $size; ++$i) {
        $id = 'catalog.item.'.$i;
        $source = new Reference('catalog.provider');
        $service = match ($i % 4) {
            0 => $builder->register($id, ArrayIterator::class)->setFactory([$source, 'getIterator']),
            1 => $builder->register($id, Closure::class)->setFactory([Closure::class, 'fromCallable'])->setArguments([[$source, 'count']]),
            2 => $builder->register($id, ArrayIterator::class)->setFactory([$source, 'getIterator']),
            3 => $builder->register($id, Closure::class)->setFactory([Closure::class, 'fromCallable'])->setArguments([[$source, 'offsetGet']]),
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
            if ($expected !== $actual || intdiv($size, 4) !== substr_count(serialize($actual), '->count(...)') || intdiv($size, 4) !== substr_count(serialize($actual), '->offsetGet(...)') || intdiv($size, 2) !== substr_count(serialize($actual), '->getIterator()')) {
                throw new LogicException('Unexpected factory output.');
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
