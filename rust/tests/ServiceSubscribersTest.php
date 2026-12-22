<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveServiceSubscribersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class ServiceSubscribersTest extends TestCase
{
    private const TAG = 'container.service_subscriber.locator';

    public function testReferencesAreFreshAndKeysRemainInOrder()
    {
        $builder = new ContainerBuilder();
        $reference = new Reference(ContainerInterface::class, 3);
        $other = new Reference('psr\container\containerinterface');
        $args = ['start' => $reference, -5 => $other, '002' => $reference, 28 => new Reference(ServiceProviderInterface::class)];
        $root = $builder->register('root')->addTag(self::TAG, ['id' => 'selected'])->addTag(self::TAG, ['id' => 'unused'])
            ->setArguments($args)->setProperties(['container' => $reference])
            ->addMethodCall('first', ['skip'])->addMethodCall('set', ['provider' => $reference], true);

        (new ResolveServiceSubscribersPass())->process($builder);

        self::assertSame(array_keys($args), array_keys($root->getArguments()));
        self::assertSame($other, $root->getArgument(-5));
        self::assertFalse($root->hasTag(self::TAG));
        $changed = [$root->getArgument('start'), $root->getArgument('002'), $root->getArgument(28), $root->getProperties()['container'], $root->getMethodCalls()[1][1]['provider']];
        self::assertCount(5, array_unique(array_map(spl_object_id(...), $changed)));
        self::assertTrue($root->getMethodCalls()[1][2]);
        foreach ($changed as $item) {
            self::assertEquals(new Reference('selected'), $item);
        }
    }

    public function testEachNestedDefinitionGetsItsOwnLocator()
    {
        $builder = new ContainerBuilder();
        $reference = new Reference(ContainerInterface::class);
        $wrapper = new IteratorArgument([$reference]);
        $inner = (new Definition('Inner', [$reference]))->addTag(self::TAG, ['id' => 'inner']);
        $plain = new Definition('Plain', [$reference]);
        $root = $builder->register('root')->setArguments([[$inner, $plain], $wrapper, $reference])->addTag(self::TAG, ['id' => 'outer']);
        $root->setFactory([$reference, 'create'])->setConfigurator([$reference, 'configure']);

        (new ResolveServiceSubscribersPass())->process($builder);

        self::assertSame('outer', (string) $root->getArgument(2));
        self::assertSame('outer', (string) $wrapper->getValues()[0]);
        self::assertSame('inner', (string) $inner->getArgument(0));
        self::assertSame($reference, $plain->getArgument(0));
        self::assertSame('outer', (string) $root->getFactory()[0]);
        self::assertSame('outer', (string) $root->getConfigurator()[0]);
    }

    public function testFalseLocatorsAndExcludedRoots()
    {
        $builder = new ContainerBuilder();
        $reference = new Reference(ServiceProviderInterface::class);
        foreach (['', '0', '00'] as $i => $id) {
            $builder->register('root.'.$i)->addTag(self::TAG, ['id' => $id])->setArguments([$reference]);
        }
        $excluded = $builder->register('excluded')->addTag('container.excluded')->addTag(self::TAG, ['id' => 'skip'])->setArguments([$reference]);
        $pass = new ResolveServiceSubscribersPass();
        $pass->process($builder);
        $pass->process($builder);

        foreach ([0, 1] as $i) {
            self::assertSame($reference, $builder->getDefinition('root.'.$i)->getArgument(0));
            self::assertFalse($builder->getDefinition('root.'.$i)->hasTag(self::TAG));
        }
        self::assertSame('00', (string) $builder->getDefinition('root.2')->getArgument(0));
        self::assertTrue($excluded->hasTag(self::TAG));
        self::assertSame($reference, $excluded->getArgument(0));
        self::assertSame('root.2', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testNestedSubscriberWithAnUntaggedParentIsStillVisited()
    {
        $builder = new ContainerBuilder();
        $inner = (new Definition('Inner', [new Reference(ContainerInterface::class)]))->addTag(self::TAG, ['id' => 'inner']);
        $builder->register('plain')->setProperties(['wrapped' => new IteratorArgument([[$inner]])]);

        (new ResolveServiceSubscribersPass())->process($builder);

        self::assertFalse($inner->hasTag(self::TAG));
        self::assertSame('inner', (string) $inner->getArgument(0));
    }

    public function testReleasingTypedAttributesCanPopulateLaterFields()
    {
        $builder = new ContainerBuilder();
        $root = $builder->register('root')->addTag(self::TAG, ['id' => 'local']);
        $root->setArguments([new TypedReference(ContainerInterface::class, ContainerInterface::class, attributes: [new class($root) {
            public function __construct(private Definition $root)
            {
            }

            public function __destruct()
            {
                $this->root->setProperties(['later' => new Reference(ServiceProviderInterface::class)]);
            }
        }])]);

        (new ResolveServiceSubscribersPass())->process($builder);

        self::assertSame(Reference::class, $root->getArgument(0)::class);
        self::assertSame('local', (string) $root->getProperties()['later']);
    }

    public function testWeakMapValueCanAddMethodCalls()
    {
        $builder = new ContainerBuilder();
        $map = new WeakMap();
        $root = $builder->register('root')->addTag(self::TAG, ['id' => 'local']);
        $root->setProperties(['container' => $key = new Reference(ContainerInterface::class)]);
        $map[$key] = new class($root) {
            public function __construct(private Definition $root)
            {
            }

            public function __destruct()
            {
                $this->root->addMethodCall('set', [new Reference(ContainerInterface::class)]);
            }
        };
        unset($key);

        (new ResolveServiceSubscribersPass())->process($builder);

        self::assertCount(0, $map);
        self::assertSame('local', (string) $root->getMethodCalls()[0][1][0]);
    }

    public function testCustomReferenceCanThrowAndThePassCanBeReused()
    {
        $builder = new ContainerBuilder();
        $root = $builder->register('root')->addTag(self::TAG, ['id' => 'subscriber']);
        $root->setArguments([new class('container') extends Reference {
            public function __toString(): string
            {
                throw new LogicException('interrupted');
            }
        }]);
        $pass = new ResolveServiceSubscribersPass();
        try {
            $pass->process($builder);
            self::fail('Expected the custom reference to run.');
        } catch (LogicException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }

        self::assertFalse($root->hasTag(self::TAG));
        self::assertNull((new ReflectionProperty($pass, 'serviceLocator'))->getValue($pass));
        $root->setArguments([$ref = new Reference(ContainerInterface::class)]);
        $pass->process($builder);
        self::assertSame($ref, $root->getArgument(0));
    }
}
