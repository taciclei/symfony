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

if ('rust' === $mode && (!function_exists('symfony_rust_instance_sharing') || !function_exists('symfony_rust_instance_guard'))) {
    throw new LogicException('Missing instance selection.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$registered = new ReflectionProperty(ContainerBuilder::class, 'definitions');
$circular = new ReflectionProperty($dumper, 'circularReferences');
$single = new ReflectionProperty($dumper, 'singleUsePrivateIds');
$early = new ReflectionProperty($dumper, 'sharesBeforeSetup');
$generate = (function (string $id, Definition $definition, bool $simple, int $count): array {
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $code = $this->addServiceInstance($id, $definition, $simple);
    }

    return [(hrtime(true) - $start) / $count, $code, $this->sharesBeforeSetup];
})->bindTo($dumper, PhpDumper::class);

$results = [];
foreach (['public', 'private', 'unshared', 'single', 'withers', 'setters', 'circular', 'private cycle', 'wither cycle', 'factory', 'long id', 'lazy'] as $kind) {
    $definition = (new Definition(stdClass::class))->setPublic(!str_starts_with($kind, 'private'))->setShared('unshared' !== $kind)->setLazy('lazy' === $kind);
    $id = 'long id' === $kind ? str_repeat("item\\a'b", 36) : 'item';
    if ('factory' === $kind) {
        $definition->setFactory([DateTimeImmutable::class, 'createFromFormat'])->setArguments(['Y-m-d', '2024-10-12']);
    }
    if (in_array($kind, ['setters', 'withers', 'wither cycle'], true)) {
        for ($j = 0; $j < 6; ++$j) {
            $definition->addMethodCall('set'.$j, [$j], 'setters' !== $kind && 2 === $j);
        }
    }
    $registered->setValue($builder, [$id => $definition]);
    $single->setValue($dumper, 'single' === $kind ? [$id => false] : []);
    $circular->setValue($dumper, str_contains($kind, 'cycle') || 'circular' === $kind ? [$id => []] : []);
    $simple = !$definition->getMethodCalls() && 'private cycle' !== $kind;
    $early->setValue($dumper, false);
    [, $expected] = $generate($id, $definition, $simple, 1);
    $early->setValue($dumper, false);
    [$results['instance '.$kind], $code, $published] = $generate($id, $definition, $simple, $iterations);
    $guard = in_array($kind, ['circular', 'private cycle'], true);
    $shared = $guard || in_array($kind, ['public', 'private', 'factory', 'long id'], true);
    if ($expected !== $code || ('private cycle' === $kind) !== $published || $guard !== str_contains($code, 'if (isset(')
        || $shared !== str_contains($code, '$container->') || ($shared && !str_contains($code, var_export($id, true)))
    ) {
        throw new LogicException('Unexpected assignment for '.$kind);
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $definition = $builder->register('item.'.$i, stdClass::class)->setPublic(true);
        if (2 > $i % 4) {
            $definition->setProperty('peer', new Reference('item.'.($i ^ 1)));
        } elseif (2 === $i % 4) {
            $definition->setShared(false);
        }
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['class' => 'CatalogCache', 'build_time' => 1234567890, 'file' => __FILE__, 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = (new PhpDumper($builder))->dump($options);
        }
        $results['sharing dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($expected !== $actual || !str_contains(serialize($actual), 'if (isset($container->services[')) {
            throw new LogicException('Unexpected circular service output.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
