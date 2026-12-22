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

foreach ([Container::class, ContainerBuilder::class, PhpDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$builder = new ContainerBuilder();
$builder->register('catalog', stdClass::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$line = new Definition('Line');
$storage = new SplObjectStorage();
$storage[$line] = new Variable('line');
(new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);

foreach ([
    'empty' => ['Cart', [], null, 'new \Cart()'],
    'qualified' => ['\Shop\Cart', [], null, 'new \Shop\Cart()'],
    'binary' => ["Shop\\\xff", [], null, "new \\Shop\\\xff()"],
    'named' => ['Shop\Cart', [1, 'active' => true], null, 'new \Shop\Cart(1, active: true)'],
    'text' => ['Shop\Cart', ['item'], null, "new \\Shop\\Cart('item')"],
    'local' => ['Shop\Cart', [$line], null, 'new \Shop\Cart($line)'],
    'nested' => ['Shop\Cart', [[1, true, $line]], null, 'new \Shop\Cart([1, true, $line])'],
    'shared' => ['Shop\Cart', [new Reference('catalog')], null, "new \\Shop\\Cart((\$container->services['catalog'] ??= new \\stdClass()))"],
    'static' => ['Store', [1, 2], ['Store', 'make'], '\Store::make(1, 2)'],
    'factory' => ['Cart', [$line, 'offset' => 4], ['Shop\Store', 'load'], '\Shop\Store::load($line, offset: 4)'],
] as $case => [$class, $arguments, $factory, $expected]) {
    $definition = (new Definition($class, $arguments))->setFactory($factory);
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $emit($definition)) {
            throw new LogicException('Unexpected expression for '.$case);
        }
    }
    if ('rust' === $mode) {
        $values = $arguments ? symfony_rust_constructor_arguments($dumper, $arguments, 63) : [];
        if (!is_array($values) || $expected !== symfony_rust_instance_expression($dumper, $factory ?? $class, $values)) {
            throw new LogicException('Missing native expression for '.$case);
        }
    }
    $count = max(500, 4 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $emit($definition);
    }
    $results['expr '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable expression for '.$case);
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
        $results['expr '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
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
        $results['expr nested '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable nested services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
