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

if ('rust' === $mode && !function_exists('symfony_rust_parameter_dump')) {
    throw new LogicException('Missing native parameter renderer.');
}

$render = Closure::bind(static fn ($dumper, $name) => $dumper->dumpParameter($name), null, PhpDumper::class);
$prepare = Closure::bind(static fn ($dumper) => $dumper->addDefaultParametersMethod(), null, PhpDumper::class);
$builder = new ContainerBuilder();
$cases = [
    'text' => 'Shop',
    'quote' => "App\\Catalog\\Men's",
    'percent' => '%%label%%',
    'integer' => 123,
    'float' => 1.25,
    'boolean' => false,
    'null' => null,
    'empty' => [],
    'dynamic' => '%env(SYMFONY_RUST_TEST_REGION)%',
    'dynamic_array' => ['%env(SYMFONY_RUST_TEST_REGION)%'],
];
foreach ([1, 8, 64] as $size) {
    for ($i = 0; $i < $size; ++$i) {
        $cases['list'.$size][] = $i;
        $cases['map'.$size]['item'.$i] = 'App\Item'.$i;
        $cases['nested'.$size]['item'.$i] = ['class' => 'App\Item'.$i, 'priority' => $i];
    }
}
foreach ($cases as $key => $value) {
    $builder->setParameter($key, $value);
}
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
$prepare($template);
// Preparing dynamic markers also exports the default values.
$exports = new ReflectionProperty($template, 'exportedVariables');
$exports->setValue($template, []);
$results = [];
foreach ([...array_keys($cases), 'absent'] as $name) {
    $warm = clone $template;
    $expected = $render($warm, $name);
    if ('rust' === $mode && ($expected !== symfony_rust_parameter_dump($warm, $name, \PHP_INT_MAX)
        || $expected !== symfony_rust_parameter_dump($fresh = clone $template, $name, \PHP_INT_MAX)
        || $exports->getValue($warm) !== $exports->getValue($fresh))
    ) {
        throw new LogicException('Missing native expression for '.$name);
    }
    $count = max(1, intdiv($iterations, max(1, (int) substr($name, strcspn($name, '0123456789')))));
    foreach (['fresh', 'warm'] as $cache) {
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = $render('fresh' === $cache ? clone $template : $warm, $name);
        }
        $results['parameter dump '.$name.' '.$cache] = (hrtime(true) - $start) / $count;
        if ($expected !== $code) {
            throw new LogicException('Parameter changed between exports.');
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    $container->setParameter('items', $cases['nested'.$size]);
    $container->setParameter('region', '%env(SYMFONY_RUST_TEST_REGION)%');
    $container->setParameter('label', 'Catalog');
    $controller = $container->register('controller', stdClass::class)->setPublic(true);
    foreach (['items', 'region', 'label'] as $name) {
        $controller->setProperty($name, new Parameter($name));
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
        $source = implode('', (array) $code);
        if ($expected !== $code || !str_contains($source, "\$container->parameters['items']") || !str_contains($source, "\$container->getParameter('region')")) {
            throw new LogicException('Unexpected complete container dump.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
