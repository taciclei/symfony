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

if ($preloaded !== class_exists(Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument::class, false)) {
    throw new RuntimeException('Unexpected expression locator preload state.');
}

if ('rust' === $mode && !function_exists('symfony_rust_expression_dump')) {
    throw new LogicException('Missing native expression locator.');
}

$builder = new ContainerBuilder();
$builder->register('product', stdClass::class)->setPublic(true);
$builder->setAlias('item', 'product')->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
$emit = Closure::bind(static fn ($factory, $prefix) => $dumper->addNewInstance($factory, $prefix), null, PhpDumper::class);
$results = [];
foreach ([
    'empty' => ['args.count()', []],
    'one' => ['arg(0) + args.get(0) + args.count()', [123]],
    'boolean' => ['arg(0)', [true]],
    'named' => ['args.get("name")', ['name' => 'Shop']],
    'typed' => ['args.getProvidedServices()', ['sku' => new TypedReference('item', 'Shop\Product')]],
    'sparse' => ['args.count()', [-2 => 3, 42 => false, 9 => null]],
    'eight' => ['args.count()', range(1, 8)],
    'large' => ['args.count()', range(1, 64)],
] as $kind => [$expression, $arguments]) {
    $definition = (new Definition('int', $arguments))->setFactory('@='.$expression);
    foreach (['inline' => '', 'return' => 'return ('] as $layout => $prefix) {
        $expected = $emit($definition, $prefix);
        if ('rust' === $mode) {
            $bindings = (new ReflectionMethod($dumper, 'addNewInstance'))->getStaticVariables();
            $locator = symfony_rust_expression_dump($dumper, $definition, $bindings['expressionBound']);
            if (!is_string($locator) || !str_starts_with($expected, $prefix.'(($args = '.$locator.') ? (')) {
                throw new LogicException('Unexpected expression locator for '.$kind);
            }
        }
        $count = max(1, intdiv($iterations, 1 + intdiv(count($arguments), 4)));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = $emit($definition, $prefix);
        }
        $results['factory '.$kind.' '.$layout] = (hrtime(true) - $start) / $count;
        if ($expected !== $code || !str_contains($code, 'Argument\ServiceLocator(')) {
            throw new LogicException('Unexpected factory expression.');
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $builder = new ContainerBuilder();
    $cart = $builder->register('cart', stdClass::class)->setPublic(true);
    for ($i = 0; $i < $size; ++$i) {
        $id = 'price'.$i;
        $builder->register($id, 'int')->setFactory('@=args.count() + 40')->setArguments(array_fill(0, $i % 9, 1));
        $cart->setProperty($id, new Reference($id));
    }
    $builder->compile();
    $count = max(1, intdiv($iterations, 32 + 8 * $size));
    foreach (['single', 'files', 'inline'] as $layout) {
        $options = ['as_files' => 'single' !== $layout, 'inline_factories' => 'inline' === $layout, 'debug' => false, 'build_time' => 1];
        $expected = (new PhpDumper($builder))->dump($options);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = (new PhpDumper($builder))->dump($options);
        }
        $results['container dump '.$size.' '.$layout] = (hrtime(true) - $start) / $count;
        if ($expected !== $code || $size !== substr_count(implode('', (array) $code), '$args->count()')) {
            throw new LogicException('Unexpected number of compiled expressions.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
