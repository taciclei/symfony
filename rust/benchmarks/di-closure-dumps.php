<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([ContainerBuilder::class, MergeExtensionConfigurationPass::class, PhpDumper::class] as $class) {
    if (PhpDumper::class !== $class && $preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_closure_dump')) {
    throw new LogicException('Missing native service closure renderer.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$builder = new ContainerBuilder();
$results = [];
$long = 'App\Catalog\Domain\Handler\PersistCatalogChanges';
foreach (['leaf', $long] as $name) {
    $builder->register($name, stdClass::class)->setPublic(true);
    $builder->register($name.'.fresh', stdClass::class)->setPublic(true)->setShared(false);
    $builder->setAlias($name.'.alias', $name)->setPublic(true);
}
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
foreach (['typed', 'plain', 'nullable', 'compound', 'optional', 'long'] as $kind) {
    foreach (['shared', 'prototype', 'alias'] as $target) {
        $id = ('long' === $kind ? $long : 'leaf').match ($target) {
            'prototype' => '.fresh',
            'alias' => '.alias',
            default => '',
        };
        $value = match ($kind) {
            'plain' => new Reference($id),
            'nullable' => new TypedReference($id, '?App\Item'),
            'compound' => new TypedReference($id, 'App\Item|App\Record'),
            'optional' => new TypedReference($id, 'App\Item', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE),
            default => new TypedReference($id, 'App\Item'),
        };
        $arg = new ServiceClosureArgument($value);
        $warm = clone $template;
        $expected = $render($warm, $arg);
        if ('rust' === $mode && ($expected !== symfony_rust_closure_dump($warm, $value, \PHP_INT_MAX)
            || $expected !== (symfony_rust_closure_dump($template, $value, \PHP_INT_MAX)[0] ?? null))
        ) {
            throw new LogicException('Expected native rendering on both a fresh and a populated export cache.');
        }
        foreach (['fresh', 'warm'] as $cache) {
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $code = $render('fresh' === $cache ? clone $template : $warm, $arg);
            }
            $results['closure dump '.$kind.' '.$target.' '.$cache] = (hrtime(true) - $start) / $iterations;
            if ($expected !== $code || !str_contains($code, '#[\Closure(name: ')) {
                throw new LogicException('Closure source changed between exports.');
            }
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    $references = [];
    for ($j = 0; $j < $size; ++$j) {
        $id = 'leaf.'.$j;
        $container->register($id, stdClass::class)->setPublic(true);
        $references['key'.$j] = new ServiceClosureArgument(new TypedReference($id, 'App\Item'));
    }
    $container->register('controller', stdClass::class)->setPublic(true)->setProperty('handlers', $references);
    $container->compile();
    $count = max(1, intdiv($iterations, 32 + 4 * $size));
    foreach (['single', 'files'] as $layout) {
        $options = ['as_files' => 'files' === $layout, 'debug' => false, 'build_time' => 1];
        $expected = (new PhpDumper($container))->dump($options);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = (new PhpDumper($container))->dump($options);
        }
        $results['container dump '.$size.' '.$layout] = (hrtime(true) - $start) / $count;
        if ($expected !== $code || !str_contains(implode('', (array) $code), '#[\Closure(name: ')) {
            throw new LogicException('Unexpected complete container dump.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
