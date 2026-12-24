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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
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

if ('rust' === $mode && !function_exists('symfony_rust_instance_statement')) {
    throw new LogicException('Missing native statement writer.');
}

$builder = new ContainerBuilder();
$builder->register('product', stdClass::class)->setPublic(true);
$builder->setParameter('price', 17);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
$locals = new SplObjectStorage();
(new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $locals);
$emit = Closure::bind(static fn ($factory, $prefix) => $dumper->addNewInstance($factory, $prefix), null, PhpDumper::class);
$results = [];
foreach ([
    'empty' => new Definition('Shop\Store'),
    'mixed' => new Definition('Shop\Store', ['id' => 42, 'title' => "Shop's"]),
    'parameter' => new Definition('Shop\Store', [new Parameter('price')]),
    'service' => new Definition('Shop\Store', [new Reference('product')]),
    'array' => new Definition('Shop\Store', [[1, 2], null, true]),
    'static' => (new Definition())->setFactory(['Shop\Maker', 'create']),
    'function' => (new Definition())->setFactory('openShop'),
    'chain' => (new Definition())->setFactory([new Definition('Shop\Maker'), 'create']),
    'reset' => (new Definition('Shop\Store'))->addTag('container.tracked_for_reset', ['method' => 'clear']),
    'mapped' => new Definition('Shop\Store'),
] as $kind => $target) {
    if ('mapped' === $kind) {
        $locals[$target] = new Variable('store');
    }
    foreach (['inline' => ['', []], 'return' => ['return (', ['item' => 7, 'stock' => false]]] as $layout => [$prefix, $arguments]) {
        $definition = (new Definition('Shop\Page', $arguments))->setFactory([$target, 'load']);
        $expected = $emit($definition, $prefix);
        for ($n = 0; $n < 4; ++$n) {
            if ($emit($definition, $prefix) !== $expected) {
                throw new LogicException('Unstable receiver for '.$kind);
            }
        }
        if ('rust' === $mode) {
            $bindings = (new ReflectionMethod($dumper, 'addNewInstance'))->getStaticVariables();
            if ($expected !== symfony_rust_instance_statement($dumper, $definition, $prefix, $bindings['statementBound'])) {
                throw new LogicException('Unexpected receiver backend for '.$kind);
            }
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $code = $emit($definition, $prefix);
        }
        $results['receiver '.$kind.' '.$layout] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $code || !str_contains($code, 'load')) {
            throw new LogicException('Unexpected receiver output.');
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $builder = new ContainerBuilder();
    $cart = $builder->register('cart', stdClass::class)->setPublic(true);
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('shop.'.$i, ArrayObject::class)->setArguments([['stock' => $i]]);
        $builder->register('items.'.$i, ArrayIterator::class)->setFactory([new Reference('shop.'.$i), 'getIterator']);
        $cart->setProperty('items'.$i, new Reference('items.'.$i));
    }
    $builder->compile();
    $count = max(2, intdiv($iterations, 32 + 8 * $size));
    foreach (['single', 'files', 'inline'] as $layout) {
        $options = ['as_files' => 'single' !== $layout, 'inline_factories' => 'inline' === $layout, 'debug' => false, 'build_time' => 1];
        $expected = (new PhpDumper($builder))->dump($options);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = (new PhpDumper($builder))->dump($options);
        }
        $results['container dump '.$size.' '.$layout] = (hrtime(true) - $start) / $count;
        if ($expected !== $code || $size !== substr_count(implode('', (array) $code), '))->getIterator()')) {
            throw new LogicException('Unexpected number of private factory calls.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
