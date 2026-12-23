<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

if ('rust' === $mode && !function_exists('symfony_rust_parameter_defaults')) {
    throw new LogicException('Missing native parameter defaults.');
}

enum ParameterDefaultMode
{
    case Shop;
}

$render = Closure::bind(static fn ($d) => $d->addDefaultParametersMethod(), null, PhpDumper::class);
$state = Closure::bind(static fn ($d) => [$d->dynamicParameters, $d->exportedVariables], null, PhpDumper::class);
$results = [];
foreach (['strings', 'list', 'nested', 'enum', 'env', 'mixed'] as $kind) {
    foreach ([1, 8, 64] as $size) {
        $builder = new ContainerBuilder();
        for ($i = 0; $i < $size; ++$i) {
            $builder->setParameter('item.'.$i, match ($kind) {
                'strings' => "Shop\\Owner's item ".$i,
                'list' => [$i, null, false, true, -$i, 1.25],
                'nested' => ['sku' => $i, 'names' => ['en' => 'Catalog', 'fr' => 'Catalogue']],
                'enum' => ['mode' => ParameterDefaultMode::Shop],
                'env' => ['area' => '%env(SYMFONY_RUST_BENCH_REGION)%'],
                'mixed' => ['id' => $i, 'area' => 'shop:%env(SYMFONY_RUST_BENCH_REGION)%', 'mode' => ParameterDefaultMode::Shop],
            });
        }
        $builder->compile();
        $template = new PhpDumper($builder);
        $template->dump(['debug' => false, 'build_time' => 1]);
        $warm = clone $template;
        $expected = $render($warm);
        [$dynamic, $exports] = $state($warm);
        if (count($dynamic) !== (in_array($kind, ['enum', 'env', 'mixed'], true) ? $size : 0) || !$exports || [[], []] !== $state($template)) {
            throw new LogicException('Unexpected default parameter state.');
        }
        if ('rust' === $mode) {
            $bag = $builder->getParameterBag();
            $rows = symfony_rust_parameter_defaults($fresh = clone $template, $bag, \PHP_INT_MAX);
            if (!is_array($rows) || $rows !== symfony_rust_parameter_defaults($warm, $bag, \PHP_INT_MAX)
                || $exports !== $state($fresh)[1] || array_keys($dynamic) !== array_keys($rows[1])
                || !str_contains($expected, $rows[0]) || !str_contains($expected, implode("\n", $rows[1]))
            ) {
                throw new LogicException('Unexpected native rows for '.$kind);
            }
        }
        $count = max(1, intdiv($iterations, $size));
        foreach (['fresh', 'warm'] as $cache) {
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $code = $render('fresh' === $cache ? clone $template : $warm);
            }
            $results['parameter defaults '.$kind.' '.$size.' '.$cache] = (hrtime(true) - $start) / $count;
            if ($expected !== $code || [$dynamic, $exports] !== $state($warm)) {
                throw new LogicException('Default parameters changed between dumps.');
            }
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $container->setParameter('item.'.$i, ['sku' => $i, 'title' => 'Item '.$i, 'settings' => [true, false, null]]);
    }
    $container->setParameter('mode', ParameterDefaultMode::Shop);
    $controller = $container->register('controller', stdClass::class)->setPublic(true);
    $controller->setProperty('item', new Parameter('item.0'))->setProperty('mode', new Parameter('mode'));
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
        $source = implode('', (array) $code);
        if ($expected !== $code || !str_contains($source, "'item.".($size - 1)."' => [") || !str_contains($source, '\ParameterDefaultMode::Shop')) {
            throw new LogicException('Unexpected default parameters.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
