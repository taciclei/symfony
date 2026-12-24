<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ReferenceRoots;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

use function symfony_rust_inline_graph as inlineGraph;
use function symfony_rust_simple_root as simpleRoot;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_simple_root') || $native !== \function_exists('symfony_rust_inline_graph')) {
    throw new \LogicException('Unexpected reference backend.');
}

$builder = new ContainerBuilder();
$source = $builder->register('catalog', \ArrayObject::class)->setPublic(true)->setArguments([['stock' => 7]]);
$builder->setAlias('stock', 'catalog')->setPublic(true);
$item = $builder->register('reader', \Closure::class)->setPublic(true)
    ->setFactory([\Closure::class, 'fromCallable'])->setArguments([[new Reference('stock'), 'offsetGet']]);
$builder->register('items', \ArrayIterator::class)->setFactory([new Reference('catalog'), 'getIterator'])->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'ReferenceRootContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options)) {
    throw new \LogicException('Unexpected reference dump.');
}
eval(substr($code, 5));
$services = new \ReferenceRootContainer();
$read = $services->get('reader');
if (7 !== $read('stock') || $services->get('catalog') !== $services->get('stock')) {
    throw new \LogicException('Unexpected reference target.');
}
$services->get('stock')['stock'] = 12;
if (12 !== $read('stock') || 12 !== $services->get('items')['stock']) {
    throw new \LogicException('Unexpected reference update.');
}

if ($native) {
    $ref = new TypedReference('stock', \ArrayObject::class);
    $item->setArguments([[$ref, 'offsetGet']]);
    $calls = ['catalog' => [1, 1, true]];
    if ([[[$item, 1]], $calls] !== inlineGraph($builder, $item, false) || null !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference graph.');
    }

    $map = new \ReflectionProperty($dumper, 'serviceCalls');
    $map->setValue($dumper, $calls);
    if (true !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference selection.');
    }
    $item->setLazy(true);
    if (null !== inlineGraph($builder, $item, false) || null !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference to a lazy closure.');
    }

    $item->setLazy(false)->setFactory(null)->setArguments([$ref, $ref]);
    $map->setValue($dumper, ['catalog' => [2, 1, true]]);
    if (null !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference reuse.');
    }
    $source->setShared(false);
    if (true !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference to an unshared service.');
    }

    $source->setShared(true);
    $item->setArguments([$ref])->setProperty('active', true);
    $map->setValue($dumper, $calls);
    if (false !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference setup.');
    }
    $item->setProperty('late', $ref);
    if (null !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference in a property.');
    }
    $item->setProperties([]);
    (new \ReflectionProperty($dumper, 'circularReferences'))->setValue($dumper, ['reader' => ['catalog' => true]]);
    if (null !== simpleRoot($dumper, 'reader', $item)) {
        throw new \LogicException('Unexpected reference cycle.');
    }
}
