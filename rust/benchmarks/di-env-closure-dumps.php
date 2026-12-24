<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

if ('rust' === $mode && !function_exists('symfony_rust_env_closure_dump')) {
    throw new LogicException('Missing native environment closure renderer.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$builder = new ContainerBuilder();
$first = $builder->getParameterBag()->resolveValue('%env(SYMFONY_RUST_BENCH_ONE)%');
$second = $builder->getParameterBag()->resolveValue('%env(SYMFONY_RUST_BENCH_TWO)%');
$builder->register('controller', stdClass::class)->setPublic(true)
    ->setProperty('first', new EnvClosureArgument($first))
    ->setProperty('second', new EnvClosureArgument($second));
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
$results = [];
foreach (['plain' => $first, 'prefix' => 'a'.$first, 'suffix' => $first.'b', 'middle' => 'a'.$first.'b', 'repeated' => $first.$first, 'pair' => $first.':'.$second] as $kind => $value) {
    foreach (['direct', 'default', 'stringable'] as $target) {
        $arg = match ($target) {
            'default' => new EnvClosureArgument($value, 42),
            'stringable' => new EnvClosureArgument($value, 'empty', true),
            default => new EnvClosureArgument($value),
        };
        $warm = clone $template;
        $expected = $render($warm, $arg);
        if ('rust' === $mode && ($expected !== symfony_rust_env_closure_dump($warm, $arg, \PHP_INT_MAX)
            || $expected !== symfony_rust_env_closure_dump(clone $template, $arg, \PHP_INT_MAX))
        ) {
            throw new LogicException('Expected native rendering on both a fresh and a populated export cache.');
        }
        foreach (['fresh', 'warm'] as $cache) {
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $code = $render('fresh' === $cache ? clone $template : $warm, $arg);
            }
            $results['env closure dump '.$kind.' '.$target.' '.$cache] = (hrtime(true) - $start) / $iterations;
            if ($expected !== $code || !str_contains($code, '$container->getEnv(')) {
                throw new LogicException('Closure source changed between exports.');
            }
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    $controller = $container->register('controller', stdClass::class)->setPublic(true);
    for ($j = 0; $j < $size; ++$j) {
        $value = $container->getParameterBag()->resolveValue('%env(SYMFONY_RUST_BENCH_'.$j.')%');
        $controller->setProperty('key'.$j, new EnvClosureArgument($value, 'empty', 0 === $j % 2));
    }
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
        if ($expected !== $code || !str_contains(implode('', (array) $code), '$container->getEnv(')) {
            throw new LogicException('Unexpected complete container dump.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
