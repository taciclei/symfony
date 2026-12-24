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
use Symfony\Component\DependencyInjection\TypedReference;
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

if ('rust' === $mode && !function_exists('symfony_rust_simple_root')) {
    throw new LogicException('Missing root planner.');
}

$builder = new ContainerBuilder();
$builder->register('catalog', ArrayObject::class)->setPublic(true);
$builder->register('other', ArrayObject::class)->setPublic(true);
$definition = $builder->register('shop.page', stdClass::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['inline_class_loader' => false, 'build_time' => 1234567890]);
$prepare = (function (Definition $item): void {
    $this->definitionVariables = new SplObjectStorage();
    $this->referenceVariables = ['shop.page' => new Variable('instance')];
    $this->serviceCalls = [];
    $this->inlinedDefinitions = $this->getDefinitionsFromArguments([$item], null, $this->serviceCalls);
})->bindTo($dumper, PhpDumper::class);
$source = new Reference('catalog');
$other = new Reference('other');
$cases = [
    'reference' => [[$source], null],
    'container' => [[new Reference('service_container')], null],
    'multiple' => [[$source, $other], null],
    'typed' => [[new TypedReference('catalog', ArrayObject::class)], null],
    'nested' => [[['items' => [$source]]], null],
    'named' => [['catalog' => $source], null],
    'method' => [[], [$source, 'getIterator']],
    'argument' => [[$other], [$source, 'offsetGet']],
    'function' => [[$source], 'count'],
    'static' => [[$source], ['Shop\Page', 'create']],
    'callable' => [[[$source, 'count']], [Closure::class, 'fromCallable']],
    'invokable' => [[$source], [Closure::class, 'fromCallable']],
];
$run = (function (Definition $definition, int $count, bool $service): array {
    $start = hrtime(true);
    if ($service) {
        for ($i = 0; $i < $count; ++$i) {
            [, $code] = $this->addService('shop.page', $definition);
        }
    } else {
        for ($i = 0; $i < $count; ++$i) {
            unset($this->definitionVariables[$definition]);
            $code = $this->addInlineService('shop.page', $definition);
        }
    }

    return [(hrtime(true) - $start) / $count, $code];
})->bindTo($dumper, PhpDumper::class);
$results = [];
foreach ([false, true] as $service) {
    $count = max(10, intdiv($iterations, $service ? 8 : 4));
    foreach ($cases as $kind => [$args, $factory]) {
        $definition->setClass(Closure::class === ($factory[0] ?? null) ? Closure::class : 'Shop\Page')->setFactory($factory)->setArguments($args);
        $prepare($definition);
        [, $expected] = $run($definition, 3, $service);
        [$results[($service ? 'service ' : 'root ').$kind], $code] = $run($definition, $count, $service);
        if ($code !== $expected || !str_contains($code, '$container') || !str_contains($code, 'return ')) {
            throw new LogicException('Unexpected service body for '.$kind);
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
