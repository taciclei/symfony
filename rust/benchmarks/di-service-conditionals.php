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
$builder->register('stock', stdClass::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$builder->getDefinition('stock')->setPublic(false);
$builder->setAlias('shop', 'catalog');
$emit = (new ReflectionMethod($dumper, 'getServiceConditionals'))->getClosure($dumper);
$available = new Reference('catalog', Container::IGNORE_ON_INVALID_REFERENCE);
$initialized = new Reference('catalog', Container::IGNORE_ON_UNINITIALIZED_REFERENCE);
$stock = new Reference('stock', Container::IGNORE_ON_UNINITIALIZED_REFERENCE);
$has = "\$container->has('catalog')";
$public = "isset(\$container->services['catalog'])";
$private = "isset(\$container->privates['stock'])";

foreach ([
    'plain' => [[1, null, true, 'label'], ''],
    'required' => [[new Reference('catalog')], ''],
    'direct' => [$available, $has],
    'initialized' => [[$initialized], $public],
    'available' => [[$available], $has],
    'private' => [[$stock], $private],
    'missing' => [[new Reference('absent', Container::IGNORE_ON_UNINITIALIZED_REFERENCE)], 'false'],
    'alias' => [[new Reference('shop', Container::IGNORE_ON_INVALID_REFERENCE)], "\$container->has('shop')"],
    'numeric' => [[new Reference('05', Container::IGNORE_ON_INVALID_REFERENCE)], "\$container->has('05')"],
    'mixed' => [[$available, $stock, $initialized], "$private && $public && $has"],
    'nested' => [[['args' => [$available, [$initialized, $stock]]]], "$public && $private && $has"],
    'repeated' => [array_fill(0, 10, [$available, $initialized]), "$public && $has"],
] as $case => [$value, $expected]) {
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $emit($value)) {
            throw new LogicException('Unexpected condition for '.$case);
        }
    }
    if ('rust' === $mode) {
        $parts = symfony_rust_service_conditionals($dumper, $value, 7);
        if ($expected !== (false === $parts ? 'false' : implode(' && ', $parts))) {
            throw new LogicException('Missing native condition for '.$case);
        }
    }
    $count = max(500, 4 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $emit($value);
    }
    $results['cond '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable condition for '.$case);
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
        $results['cond '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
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
        $results['cond nested '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable nested services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
