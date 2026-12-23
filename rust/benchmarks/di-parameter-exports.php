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

if ('rust' === $mode && !function_exists('symfony_rust_parameter_export')) {
    throw new LogicException('Missing native parameter exporter.');
}

enum ParameterExportMode
{
    case Shop;
}

$render = Closure::bind(static fn ($d, $values, $indent, &$enum) => $d->exportParameters($values, '', $indent, $enum), null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
$exports = new ReflectionProperty($template, 'exportedVariables');
if ($exports->getValue($template)) {
    throw new LogicException('The initial export cache must be empty.');
}
$results = [];
foreach (['list', 'map', 'sparse', 'nested', 'repeated', 'enum', 'flags', 'empty'] as $kind) {
    foreach ('empty' === $kind ? [0] : [1, 8, 64] as $size) {
        $values = [];
        for ($i = 0; $i < $size; ++$i) {
            $key = match ($kind) {
                'list', 'enum' => $i,
                'sparse' => 3 * $i - 1,
                default => 'item.'.$i,
            };
            $values[$key] = match ($kind) {
                'list' => $i,
                'nested' => ['label' => 'Label '.$i, 'features' => ['active' => true, 'priority' => -$i]],
                'repeated' => 'App\Catalog\Item',
                'enum' => ParameterExportMode::Shop,
                'flags' => false,
                default => "Shop\\Owner's item ".$i,
            };
        }
        $indent = 'flags' === $kind ? 8 : 12;
        $warm = clone $template;
        $expectedEnum = false;
        $expected = $render($warm, $values, $indent, $expectedEnum);
        $native = $expectedEnum ? [$expected] : $expected;
        if ('rust' === $mode && ($native !== symfony_rust_parameter_export($warm, $values, $indent, \PHP_INT_MAX)
            || $native !== symfony_rust_parameter_export($fresh = clone $template, $values, $indent, \PHP_INT_MAX)
            || $exports->getValue($warm) !== $exports->getValue($fresh))
        ) {
            throw new LogicException('Missing native parameter export for '.$kind);
        }
        $count = max(1, intdiv($iterations, max(1, $size)));
        foreach (['fresh', 'warm'] as $cache) {
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $enum = false;
                $code = $render('fresh' === $cache ? clone $template : $warm, $values, $indent, $enum);
            }
            $results['parameter export '.$kind.' '.$size.' '.$cache] = (hrtime(true) - $start) / $count;
            if ($expected !== $code || $enum !== ('enum' === $kind)) {
                throw new LogicException('Unexpected enum flag or source.');
            }
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $container->setParameter('item.'.$i, ['sku' => $i, 'title' => 'Item '.$i, 'settings' => [true, false, null]]);
    }
    $container->setParameter('mode', ParameterExportMode::Shop);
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
        if ($expected !== $code || !str_contains($source, "'item.".($size - 1)."' => [") || !str_contains($source, '\ParameterExportMode::Shop')) {
            throw new LogicException('Unexpected default parameters.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
