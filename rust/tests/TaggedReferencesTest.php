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
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class TaggedReferencesTest extends TestCase
{
    use PriorityTaggedServiceTrait;

    public function testNamedReferencesKeepTheOriginalKeyAndPrivateConstructorState()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register(stdClass::class, stdClass::class);
        $keys = ['007', '7', -2, "nul\0\xff", '', stdClass::class];
        $expected = [];
        foreach ($keys as $key) {
            $definition->addTag('role', ['key' => $key]);
            $expected[$key] = new TypedReference(stdClass::class, stdClass::class, ContainerBuilder::EXCEPTION_ON_INVALID_REFERENCE, stdClass::class === $key ? null : $key);
        }

        $tag = new TaggedIteratorArgument('role', 'key');
        $refs = $this->findAndSortTaggedServices($tag, $builder);
        self::assertSame(array_keys($expected), array_keys($refs));
        self::assertSame(serialize($expected), serialize($refs));
        foreach ($refs as $key => $ref) {
            self::assertSame((array) $expected[$key], (array) $ref);
            self::assertSame($expected[$key]->getName(), $ref->getName());
            self::assertSame([], $ref->getAttributes());
            self::assertSame(ContainerBuilder::EXCEPTION_ON_INVALID_REFERENCE, $ref->getInvalidBehavior());
        }
        self::assertNotSame($refs[7], $refs['007']);
    }

    public function testTheWinningReferenceCanHaveADifferentClass()
    {
        $builder = new ContainerBuilder();
        $builder->register('first', stdClass::class)->addTag('role', ['priority' => 7, 'key' => '0']);
        $builder->register('other', ArrayObject::class)->addTag('role', ['priority' => 3, 'key' => '00']);
        $builder->register('last')->addTag('role', ['priority' => -7, 'key' => 0]);
        $builder->register('unnamed', stdClass::class)->addTag('role', ['priority' => 1, 'key' => 'renamed']);
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame([0, '00', 'renamed'], array_keys($refs));
        self::assertSame(Reference::class, $refs[0]::class);
        self::assertSame('last', (string) $refs[0]);
        self::assertSame(ArrayObject::class, $refs['00']->getType());
        self::assertNull($refs['renamed']->getName());
    }

    public function testRepeatedPassesCreateFreshReferencesAndKeepEarlierSnapshots()
    {
        $builder = new ContainerBuilder();
        $iterator = new TaggedIteratorArgument('role', 'name');
        $builder->register('consumer')->addArgument($iterator)->addTag('role');
        $item = $builder->register(stdClass::class, stdClass::class)->addTag('role', ['name' => 'initial']);
        $pass = new ResolveTaggedIteratorArgumentPass();
        $pass->process($builder);
        $first = $iterator->getValues();
        $item->addTag('role', ['name' => 'second']);
        $pass->process($builder);
        $second = $iterator->getValues();
        self::assertSame(['initial'], array_keys($first));
        self::assertSame(['initial', 'second'], array_keys($second));
        self::assertNotSame($first['initial'], $second['initial']);
        self::assertSame('second', $second['second']->getName());
        self::assertSame('initial', $first['initial']->getName());
    }

    public function testLargeSortedBatchPreservesOccurrencesAcrossTheStackBufferLimit()
    {
        $builder = new ContainerBuilder();
        $even = $odd = [];
        for ($i = 0; $i < 129; ++$i) {
            $builder->register('item.'.$i, stdClass::class)
                ->addTag('role', ['key' => 'a'.$i, 'priority' => '+01'])
                ->addTag('role', ['key' => 'b'.$i, 'priority' => 1]);
            $even['a'.$i] = $odd['b'.$i] = 'item.'.$i;
        }
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame($even + $odd, array_map('strval', $refs));
        self::assertNotSame($refs['a0'], $refs['b0']);
    }

    public function testPlainListsDoNotInferTypesFromDefinitions()
    {
        $builder = new ContainerBuilder();
        $builder->register(stdClass::class, stdClass::class)->addTag('role');
        $builder->register('another', ArrayObject::class)->addTag('role', ['priority' => 3]);
        $refs = $this->findAndSortTaggedServices('role', $builder);
        self::assertSame(serialize([new Reference('another'), new Reference(stdClass::class)]), serialize($refs));
        self::assertSame(Reference::class, $refs[1]::class);
    }

    public function testConstraintsApplyBeforeResolvingTheWinningKey()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->addTag('role', ['key' => 'x', 'after' => 'last']);
        $builder->register('last', stdClass::class)->addTag('role', ['key' => 'x']);
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame(['x' => 'first'], array_map('strval', $refs));
        self::assertSame(Reference::class, $refs['x']::class);
    }
}
