<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CheckFactoryBuilderCircularReferencePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_factory_builder_cycle as factoryBuilderCycle;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_factory_builder_cycle')) {
    throw new LogicException('Missing builder traversal.');
}

$pass = new CheckFactoryBuilderCircularReferencePass();
$container = new ContainerBuilder();
$container->register('removed');
$container->register('product')->setFactory(new Reference('alias'));
$container->setAlias('alias', 'maker');
$maker = $container->register('maker')->setProperty('use', [new Reference('optional'), new Reference('middle')]);
$middle = $container->register('middle')->addArgument(new Reference('product'));
$container->removeDefinition('removed');
$expected = ['product', 'maker', 'middle', 'product'];
if ($native && $expected !== factoryBuilderCycle($container)) {
    throw new LogicException('Missing native factory path.');
}

try {
    $pass->process($container);
    throw new LogicException('Expected the factory to need its product.');
} catch (ServiceCircularReferenceException $e) {
    if ($expected !== $e->getPath()) {
        throw new LogicException('Incorrect factory path.');
    }
}

$middle->setLazy(true);
$pass->process($container);
if ($native && true !== factoryBuilderCycle($container)) {
    throw new LogicException('Lazy service failed to interrupt the path.');
}

if ('limits' === $phase && $native) {
    $maker->setProperty('use', array_fill(0, 65537, true));
    if (null !== factoryBuilderCycle($container)) {
        throw new LogicException('Unbounded factory traversal.');
    }
    $container->setDefinition('ghost', (new ReflectionClass(Definition::class))->newLazyGhost(static function (): void {
        throw new LogicException('Unexpected lazy initializer.');
    }));
    $maker->setProperties([]);
    if (null !== factoryBuilderCycle($container) || null !== factoryBuilderCycle(null) || null !== factoryBuilderCycle(new class extends ContainerBuilder {})) {
        throw new LogicException('Unexpected custom traversal.');
    }
}

if ('lifetime' === $phase) {
    unset($maker, $middle, $container);
    for ($i = 0; $i < 4096; ++$i) {
        $builder = new ContainerBuilder();
        $inline = (new Definition())->setConfigurator(new Reference('product'));
        $weak = WeakReference::create($inline);
        $builder->register('product')->setFactory($inline);
        try {
            $pass->process($builder);
            throw new LogicException('Missing inline cycle.');
        } catch (ServiceCircularReferenceException $e) {
            unset($e);
        }
        unset($builder, $inline);
        if (null !== $weak->get()) {
            throw new LogicException('Retained the factory builder.');
        }
    }
}

echo "Factory builder checks passed ($phase).\n";
