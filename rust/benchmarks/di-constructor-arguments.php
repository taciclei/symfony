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
use Symfony\Component\DependencyInjection\Parameter;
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

$results = [];
$builder = new ContainerBuilder();
$builder->register('catalog', stdClass::class)->setPublic(true);
$builder->register('page', stdClass::class)->setPublic(true)->setProperty('value', 1);
$builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false)->setProperty('value', 2);
$builder->register('main', stdClass::class)->setPublic(true)->setSynthetic(true);
$builder->compile();
$builder->setAlias('view', 'page');
$builder->setAlias('shop', 'catalog');
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$setter = (new ReflectionMethod($dumper, 'addServiceMethodCalls'))->getClosure($dumper);
foreach ([
    'integer' => [[1], 'new \Cart(1)'],
    'float' => [[0.25], 'new \Cart(0.25)'],
    'scalar' => [[1, null, true, \PHP_INT_MIN, false, 0], 'new \Cart(1, NULL, true, '.var_export(\PHP_INT_MIN, true).', false, 0)'],
    'text' => [['alpha', 'beta', 'alpha', 'book'], "new \\Cart('alpha', 'beta', 'alpha', 'book')"],
    'named' => [['key' => 123, 'title' => 'alpha', 'quantity' => 1, 'show' => true], "new \\Cart(key: 123, title: 'alpha', quantity: 1, show: true)"],
    'sparse' => [[4 => false, -2 => 'item', 'quantity' => 5], "new \\Cart(false, 'item', quantity: 5)"],
    'list' => [[[1, 2, 3, 4, true, 'alpha']], "new \\Cart([1, 2, 3, 4, true, 'alpha'])"],
    'map' => [[['sku' => 'book', 'enabled' => true, 5 => ['a' => 'b']]], "new \\Cart(['sku' => 'book', 'enabled' => true, 5 => ['a' => 'b']])"],
    'alias' => [[new Reference('shop')], "new \\Cart((\$container->services['catalog'] ??= new \\stdClass()))"],
    'mixed' => [[new Reference('view'), 9, 'active' => true], "new \\Cart((\$container->services['page'] ?? self::getPageService(\$container)), 9, active: true)"],
    'current' => [[[41]], '41'],
    'factory' => [[1, 2, 3, 4], '\Cart::build(1, 2, 3, 4)'],
    'setter' => [[1, false, 'label' => 'alpha'], "        \$page->fill(1, false, label: 'alpha');\n"],
] as $case => [$arguments, $expected]) {
    $definition = new Definition('Cart', $arguments);
    if ('current' === $case) {
        $definition->setFactory('current');
    } elseif ('factory' === $case) {
        $definition->setFactory(['Cart', 'build']);
    } elseif ('setter' === $case) {
        $definition->addMethodCall('fill', $arguments);
    }
    $run = 'setter' === $case ? static fn () => $setter($definition, 'page', null) : static fn () => $emit($definition);
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $run()) {
            throw new LogicException('Unexpected generated arguments for '.$case);
        }
    }
    if ('rust' === $mode && !is_array(symfony_rust_constructor_arguments($dumper, $arguments, 63))) {
        throw new LogicException('Missing native arguments for '.$case);
    }
    $count = max(500, 4 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $run();
    }
    $results['args '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable arguments for '.$case);
    }
}

foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $id = 'catalog.item.'.$i;
        $service = match ($i % 4) {
            0 => $builder->register($id, '\\'.stdClass::class),
            1 => $builder->register($id, Parameter::class)->setArguments(['item.name']),
            2 => $builder->register($id, DateTimeImmutable::class)->setFactory(['\\'.DateTimeImmutable::class, 'createFromFormat'])->setArguments(['Y-m-d', '2025-01-01']),
            3 => $builder->register($id, '\\'.Parameter::class)->setArguments(['item.price']),
        };
        $service->setPublic(true);
    }
    $builder->compile();

    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (intdiv($size + 3, 4) !== substr_count($code, 'new \stdClass()')
            || intdiv($size, 2) !== substr_count($code, 'new \\'.Parameter::class.'(')
            || intdiv($size, 4) !== substr_count($code, '\DateTimeImmutable::createFromFormat(')
        ) {
            throw new LogicException('Invalid class references in generated code.');
        }

        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['args '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable class references for '.$layout);
        }
    }
}
foreach ([4, 64] as $size) {
    $builder = new ContainerBuilder();
    $builder->register('catalog', stdClass::class)->setPublic(true);
    for ($i = 0; $i < $size; ++$i) {
        $item = new Definition(ArrayObject::class, [[new Reference('catalog')]]);
        $builder->register('page.'.$i, ArrayObject::class)
            ->setPublic(true)
            ->setArguments([[$item, new Reference('catalog')]]);
    }
    $builder->compile();

    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (2 * $size !== substr_count($code, 'new \ArrayObject(')) {
            throw new LogicException('Missing nested service.');
        }

        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['args nested '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable nested services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
