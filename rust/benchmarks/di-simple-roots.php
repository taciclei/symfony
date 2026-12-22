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
$definition = $builder->register('shop.page', stdClass::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['inline_class_loader' => false, 'build_time' => 1234567890]);
$prepare = (function (): void {
    $this->definitionVariables = new SplObjectStorage();
    $this->referenceVariables = [];
    $this->serviceCalls = [];
    $this->inlinedDefinitions = new SplObjectStorage();
})->bindTo($dumper, PhpDumper::class);
$configure = static function (Definition $item, string $kind): void {
    $item->setClass('Shop\Page')->setArguments([])->setFactory(null)->setShared(true);
    $item->setProperties([])->setMethodCalls([])->setConfigurator(null)->clearTag('container.tracked_for_reset');
    match ($kind) {
        'plain' => null,
        'unshared' => $item->setShared(false),
        'scalars' => $item->setArguments([1, 'cart', true, null, -2.5]),
        'nested' => $item->setArguments([['a' => [3, 7], 'b' => ['price' => 42]]]),
        'named' => $item->setArguments(['item' => 'cart', 'qty' => 2]),
        'static' => $item->setFactory(['Shop\Page', 'load'])->setArguments([3]),
        'function' => $item->setFactory('strval')->setArguments([8]),
        'property' => $item->setProperty('value', 'yes'),
        'setter' => $item->addMethodCall('load', [2]),
        'wither' => $item->addMethodCall('withItem', ['item'], true),
        'configure' => $item->setConfigurator(['Shop\Setup', 'run']),
        'mixed' => $item->setProperty('key', 3)->addMethodCall('load', [3])->setConfigurator('prepare'),
    };
};
$kinds = ['plain', 'unshared', 'scalars', 'nested', 'named', 'static', 'function', 'property', 'setter', 'wither', 'configure', 'mixed'];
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
    foreach ($kinds as $kind) {
        $configure($definition, $kind);
        $prepare();
        [, $expected] = $run($definition, 3, $service);
        [$results[($service ? 'service ' : 'root ').$kind], $code] = $run($definition, $count, $service);
        if ($code !== $expected || !str_contains($code, 'function' === $kind ? '\strval(8)' : 'Shop\Page')) {
            throw new LogicException('Unexpected service body for '.$kind);
        }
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
