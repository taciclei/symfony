<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

if ('rust' === $mode && !function_exists('symfony_rust_array_dump')) {
    throw new LogicException('Missing native array renderer.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->register('handler', stdClass::class)->setPublic(true);
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
$results = [];
foreach (['named', 'list', 'sparse', 'repeated', 'escaped', 'nested', 'references'] as $kind) {
    foreach ([1, 8, 64] as $size) {
        $values = [];
        for ($i = 0; $i < $size; ++$i) {
            $class = 'App\Catalog\Handler'.$i;
            $key = match ($kind) {
                'list' => $i,
                'sparse' => 2 * $i + 1,
                'escaped' => 'rate%%'.$i,
                default => 'key'.$i,
            };
            $values[$key] = match ($kind) {
                'repeated' => 'App\Catalog\CommonHandler',
                'references' => new Reference('handler'),
                'nested' => ['class' => $class, 'priority' => $i],
                default => $class,
            };
        }
        if ('nested' === $kind || 'references' === $kind) {
            $arg = $values;
        } else {
            $arg = new TaggedClassMapArgument('work', 'key');
            $arg->setValues($values);
        }
        $warm = clone $template;
        $expected = $render($warm, $arg);
        if ('rust' === $mode && ($expected !== symfony_rust_array_dump($warm, $values, true, \PHP_INT_MAX)
            || $expected !== symfony_rust_array_dump(clone $template, $values, true, \PHP_INT_MAX))
        ) {
            throw new LogicException('Expected native rendering with both a fresh and a populated export cache.');
        }
        $count = max(1, intdiv($iterations, $size));
        foreach (['fresh', 'warm'] as $cache) {
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $code = $render('fresh' === $cache ? clone $template : $warm, $arg);
            }
            $results['class map dump '.$kind.' '.$size.' '.$cache] = (hrtime(true) - $start) / $count;
            if ($expected !== $code || !str_contains($code, 'references' === $kind ? 'handler' : 'Handler')) {
                throw new LogicException('Array source changed between exports.');
            }
        }
    }
}

$empty = new TaggedClassMapArgument('missing');
if ('rust' === $mode && '[]' !== symfony_rust_array_dump($template, [], true, \PHP_INT_MAX)) {
    throw new LogicException('Expected an empty class map.');
}
foreach (['fresh', 'warm'] as $cache) {
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $code = $render('fresh' === $cache ? clone $template : $template, $empty);
    }
    $results['class map dump empty 0 '.$cache] = (hrtime(true) - $start) / $iterations;
    if ('[]' !== $code) {
        throw new LogicException('The empty map changed.');
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $container->register('handler.'.$i, stdClass::class)->addResourceTag('work', ['key' => 'item.'.$i]);
    }
    $controller = $container->register('controller', stdClass::class)->setPublic(true);
    $controller->setProperty('classes', new TaggedClassMapArgument('work', 'key'));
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
        if ($expected !== $code || !str_contains(implode('', (array) $code), "'item.".($size - 1)."' => 'stdClass'")) {
            throw new LogicException('Unexpected complete container dump.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
