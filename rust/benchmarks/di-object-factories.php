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
use Symfony\Component\DependencyInjection\TypedReference;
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
$builder->register('page', stdClass::class)->setPublic(true)->setProperty('count', 2);
$builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false)->setProperty('count', 1);
$builder->register('main', stdClass::class)->setPublic(true)->setSynthetic(true);
$builder->compile();
$builder->setAlias('shop', 'catalog');
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$factory = new Definition('Factory');
$storage = new SplObjectStorage();
$storage[$factory] = new Variable('maker');
(new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
$catalog = new Reference('catalog');
$main = new Reference('main');
$service = "(\$container->services['catalog'] ??= new \\stdClass())";
$synthetic = "(\$container->services['main'] ?? \$container->get('main', 1))";

foreach ([
    'local' => [$factory, 'make', [], '$maker', ''],
    'container' => [new Reference('service_container'), '__invoke', [], '$container', ''],
    'shared' => [$catalog, 'load', [], $service, ''],
    'synthetic' => [$main, 'load', [], $synthetic, ''],
    'alias' => [new Reference('shop'), 'make', [1], $service, '1'],
    'typed' => [new TypedReference('catalog', 'Product'), 'build', [], $service, ''],
    'named' => [$factory, 'create', ['label' => 'book', 'active' => true], '$maker', "label: 'book', active: true"],
    'mixed' => [$main, 'get', [1, $catalog, 'enabled' => true], $synthetic, "1, {$service}, enabled: true"],
    'method' => [new Reference('page'), 'make', [], "(\$container->services['page'] ?? self::getPageService(\$container))", ''],
    'fresh' => [new Reference('fresh'), 'make', [1], "(isset(\$container->factories['fresh']) ? \$container->factories['fresh'](\$container) : self::getFreshService(\$container))", '1'],
    'optional' => [new Reference('missing', Container::NULL_ON_INVALID_REFERENCE), 'load', [], "(\$container->services['missing'] ?? \$container->get('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE))", ''],
    'list' => [$catalog, 'make', [['a', 'b'], true], $service, "['a', 'b'], true"],
] as $case => [$target, $method, $arguments, $receiver, $parameters]) {
    $definition = (new Definition('Page', $arguments))->setFactory([$target, $method]);
    $prefix = $receiver.'->'.$method.'(';
    $expected = $prefix.$parameters.')';
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $emit($definition)) {
            throw new LogicException('Unexpected factory for '.$case);
        }
    }
    if ('rust' === $mode && $prefix !== symfony_rust_object_factory($dumper, $definition->getFactory(), 63)) {
        throw new LogicException('Missing native factory for '.$case);
    }
    $count = max(500, 4 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $emit($definition);
    }
    $results['make '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable factory for '.$case);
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
        $results['make '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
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
        $results['make nested '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable nested services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
