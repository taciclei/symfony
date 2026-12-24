<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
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

if ('rust' === $mode && !function_exists('symfony_rust_iterator_dump')) {
    throw new LogicException('Missing native iterator renderer.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$builder = new ContainerBuilder();
$results = [];
for ($i = 0; $i < 64; ++$i) {
    $builder->register('leaf.'.$i, stdClass::class)->setShared((bool) ($i % 2))->setPublic(true);
}
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
foreach (['typed', 'plain', 'numeric', 'literal', 'optional', 'mixed'] as $kind) {
    foreach ([1, 8, 64] as $size) {
        $values = [];
        for ($j = 0; $j < $size; ++$j) {
            $id = 'leaf.'.$j;
            $key = 'numeric' === $kind ? $j : 'key'.$j;
            $values[$key] = match ($kind) {
                'typed' => new TypedReference($id, 'App\Item'),
                'literal' => 'text'.$j,
                'optional' => new Reference($id, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE),
                'mixed' => $j % 2 ? new TypedReference($id, '?Item') : $j,
                default => new Reference($id),
            };
        }
        $arg = new IteratorArgument($values);
        $warm = clone $template;
        $expected = $render($warm, $arg);
        if ('rust' === $mode && ($expected !== symfony_rust_iterator_dump($warm, $values, \PHP_INT_MAX)
            || $expected !== (symfony_rust_iterator_dump($template, $values, \PHP_INT_MAX)[0] ?? null))
        ) {
            throw new LogicException('Expected native rendering on both a fresh and a populated export cache.');
        }
        $count = max(1, intdiv($iterations, $size));
        foreach (['fresh', 'warm'] as $cache) {
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $code = $render('fresh' === $cache ? clone $template : $warm, $arg);
            }
            $results['iterator dump '.$kind.' '.$size.' '.$cache] = (hrtime(true) - $start) / $count;
            if ($expected !== $code || !str_contains($code, 'new RewindableGenerator(')) {
                throw new LogicException('Iterator source changed between exports.');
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
        $references['key'.$j] = new TypedReference($id, 'App\Item');
    }
    $container->register('controller', stdClass::class)->setPublic(true)->setProperty('handlers', new IteratorArgument($references));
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
        if ($expected !== $code || !str_contains(implode('', (array) $code), 'new RewindableGenerator(')) {
            throw new LogicException('Unexpected complete container dump.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
