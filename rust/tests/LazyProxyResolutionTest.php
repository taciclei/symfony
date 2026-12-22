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
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveLazyProxyPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class LazyProxyResolutionTest extends TestCase
{
    public function testNestedProxyInMethodAndPropertyUsesResolvedParameter()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('model', ArrayObject::class);
        $builder->register('42', '%model%');
        $builder->setAlias('alias', '42');
        $builder->setAlias('outer', 'alias');
        $builder->register('plain');
        $builder->register('consumer')
            ->addMethodCall('accept', [new Definition(null, [[$call = new LazyProxyArgument(new TypedReference('outer', Countable::class))]])])
            ->setProperty('store', $property = new LazyProxyArgument(new Reference('outer')));
        $builder->register('end');

        (new ResolveLazyProxyPass())->process($builder);

        self::assertSame((string) $call->getValues()[2], (string) $property->getValues()[2]);
        self::assertSame(ArrayObject::class, $builder->getDefinition((string) $call->getValues()[2])->getClass());
    }

    public function testAlreadyLazyAliasPreservesReferenceAndExplicitInterfaces()
    {
        $builder = new ContainerBuilder();
        $builder->register('store', ArrayObject::class)->setLazy(true);
        $builder->setAlias('outer', 'store');
        $reference = new Reference('outer');
        $service = $builder->register('consumer')
            ->setArguments([new LazyProxyArgument($reference), $explicit = new LazyProxyArgument($reference, Countable::class)]);
        (new ResolveLazyProxyPass())->process($builder);
        self::assertSame($reference, $service->getArgument(0));
        self::assertSame([['interface' => Countable::class]], $builder->getDefinition((string) $explicit->getValues()[2])->getTag('proxy'));
    }

    public function testCallbackCanChangeLaterDefinitions()
    {
        $builder = new ContainerBuilder();
        $builder->register('before')->addArgument(new LazyProxyArgument(new Reference('store')));
        $builder->register('first');
        $target = $builder->register('store', ArrayObject::class);
        $consumer = $builder->register('consumer');
        $builder->register('last');
        $mutator = new class($target, $consumer) extends Definition {
            public function __construct(private Definition $target, private Definition $consumer)
            {
                parent::__construct();
            }

            public function hasTag(string $name): bool
            {
                $this->target->setLazy(true);
                $this->consumer->setArguments([new LazyProxyArgument(new Reference('store'))]);

                return false;
            }
        };
        $builder->setDefinition('first', $mutator);
        (new ResolveLazyProxyPass())->process($builder);
        self::assertInstanceOf(Reference::class, $builder->getDefinition('before')->getArgument(0)->getValues()[2]);
        self::assertInstanceOf(Reference::class, $consumer->getArgument(0));
        self::assertSame('store', (string) $consumer->getArgument(0));
    }

    public function testDynamicDefinitionKeepsLookupOrder()
    {
        $builder = new ContainerBuilder();
        $store = new class(ArrayObject::class) extends Definition {
            public array $events = [];

            public function isLazy(): bool
            {
                $this->events[] = 'lazy';
                $this->setClass(DateTime::class);

                return false;
            }

            public function getClass(): ?string
            {
                $this->events[] = 'class';

                return parent::getClass();
            }
        };
        $builder->setDefinition('store', $store);
        $proxy = ResolveLazyProxyPass::createProxyDefinition($builder, new Reference('store'));
        self::assertSame(DateTime::class, $proxy->getClass());
        self::assertSame(['class', 'lazy', 'class'], $store->events);
    }

    public function testPassCanBeReusedAfterRejectedUnion()
    {
        $builder = new ContainerBuilder();
        $builder->register('a', ArrayObject::class)->setLazy(true);
        $consumer = $builder->register('broken')->addArgument(new LazyProxyArgument(new TypedReference('a', 'A|B')));
        $pass = new ResolveLazyProxyPass();
        try {
            $pass->process($builder);
            self::fail('Expected a union type error.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('service "broken"', $e->getMessage());
        }
        $consumer->setArguments([new LazyProxyArgument($reference = new Reference('a'))]);
        $pass->process($builder);
        self::assertSame($reference, $consumer->getArgument(0));
    }

    public function testExcludedAndOrdinaryDefinitionsKeepTheirOrder()
    {
        $builder = new ContainerBuilder();
        $builder->register('0', ArrayObject::class);
        $builder->register('unused');
        $builder->removeDefinition('unused');
        $builder->register('middle')->addArgument($argument = new LazyProxyArgument(new Reference('0')));
        $builder->register('19');
        $builder->register('excluded')->addTag('container.excluded')->addArgument($ignored = new LazyProxyArgument(new Reference('missing')));

        $pass = new ResolveLazyProxyPass();
        $pass->process($builder);
        self::assertSame('19', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
        self::assertNull($ignored->getValues()[2]);
        self::assertInstanceOf(Reference::class, $argument->getValues()[2]);
    }
}
