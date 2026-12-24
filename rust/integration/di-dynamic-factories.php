<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\DynamicFactories;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

use function symfony_rust_instance_statement as instanceStatement;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_statement')) {
    throw new \LogicException('Unexpected dynamic factory backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$create = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$container = new Reference('service_container');
$local = new Variable('reader');
$bound = 0;
foreach ([[$local, "[\$reader, 'read']"], [$container, '$container->read']] as [$target, $expected]) {
    $definition = (new Definition())->setFactory([$target, 'read']);
    foreach ([[[], ''], [[7], '7']] as [$values, $parameters]) {
        $definition->setArguments($values);
        $code = 'return '.$expected.'('.$parameters.");\n";
        for ($i = 0; $i < 4; ++$i) {
            if ($code !== $create($definition, 'return ')) {
                throw new \LogicException('Unexpected dynamic factory statement.');
            }
        }
        if ($native) {
            $more = instanceStatement($dumper, $definition, 'return ', $bound);
            if (!\is_int($more) || !$more || $code !== instanceStatement($dumper, $definition, 'return ', $bound | $more)) {
                throw new \LogicException('Unexpected dynamic factory binding.');
            }
            $bound |= $more;
        }
    }
}

$closure = (new Definition(\Closure::class))->setFactory([\Closure::class, 'fromCallable']);
foreach ([[$container, '$container->__invoke(...)'], [[$container, 'has'], '$container->has(...)'], [[$local, 'has'], "[\$reader, 'has'](...)"]] as [$argument, $expected]) {
    $closure->setArguments([$argument]);
    if ($expected !== $create($closure) || ($native && $expected !== instanceStatement($dumper, $closure, '', \PHP_INT_MAX))) {
        throw new \LogicException('Unexpected dynamic callable.');
    }
}

if ($native) {
    $closure->setArguments([$container]);
    foreach ([(clone $closure)->setLazy(true), (clone $closure)->setClass('Shop\Action'), (clone $closure)->setArguments([$local]), (clone $closure)->setArguments([[$container, 'bad-name']])] as $invalid) {
        if (null !== instanceStatement($dumper, $invalid, '', \PHP_INT_MAX)) {
            throw new \LogicException('Unexpected dynamic callable shortcut.');
        }
    }
}

$builder = new ContainerBuilder();
$builder->register('catalog', \ArrayObject::class)->setPublic(true)->setArguments([['stock' => 7]]);
for ($i = 0; $i < 4; ++$i) {
    $builder->register('items.'.$i, \ArrayIterator::class)->setFactory([new Reference('catalog'), 'getIterator'])->setPublic(true);
    $builder->register('read.'.$i, \Closure::class)->setFactory([\Closure::class, 'fromCallable'])->setArguments([[new Reference('catalog'), 'offsetGet']])->setPublic(true);
}
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'DynamicFactoryContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options)) {
    throw new \LogicException('Unexpected dynamic factory dump.');
}
eval(substr($code, 5));
$services = new \DynamicFactoryContainer();
for ($i = 0; $i < 4; ++$i) {
    $services->get('catalog')['stock'] = $i;
    if ($i !== $services->get('items.'.$i)['stock'] || $i !== $services->get('read.'.$i)('stock')) {
        throw new \LogicException('Unexpected dynamic factory service.');
    }
}
