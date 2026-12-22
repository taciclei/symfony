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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class TaggedIteratorPassTest extends TestCase
{
    public function testLastActiveRootSurvivesAnExcludedContainer()
    {
        $pass = new ResolveTaggedIteratorArgumentPass();
        $id = new ReflectionProperty($pass, 'currentId');
        $builder = new ContainerBuilder();
        $builder->register('007')->addMethodCall('set', [[new Reference('other')]]);
        $builder->register('ignored')->addTag('container.excluded');
        $pass->process($builder);
        self::assertSame('007', $id->getValue($pass));

        $empty = new ContainerBuilder();
        $empty->getDefinition('service_container')->addTag('container.excluded');
        $pass->process($empty);
        self::assertSame('007', $id->getValue($pass));
        $empty->register('23');
        $pass->process($empty);
        self::assertSame('23', $id->getValue($pass));
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
    }

    public function testNestedIteratorUsesTheOuterServiceForExclusion()
    {
        $builder = new ContainerBuilder();
        $builder->register('a')->addTag('work');
        $builder->register('b')->addTag('work', ['priority' => 5]);
        $builder->register('c')->addTag('work', ['priority' => 5]);
        $iterator = new TaggedIteratorArgument('work', exclude: ['a']);
        $nested = new Definition(null, [new IteratorArgument([[$iterator]])]);
        $builder->register('self')->addTag('work')->setProperty('nested', $nested);
        (new ResolveTaggedIteratorArgumentPass())->process($builder);

        self::assertEquals([new Reference('b'), new Reference('c')], $iterator->getValues());
        self::assertSame($iterator, $nested->getArgument(0)->getValues()[0][0]);
    }

    public function testSharedIteratorIsResolvedAtEachVisit()
    {
        $builder = new ContainerBuilder();
        $iterator = new TaggedIteratorArgument('work');
        $builder->register('a')->addTag('work')->addArgument($iterator);
        $builder->register('b')->addTag('work')->addMethodCall('set', [$iterator]);
        $builder->register('skip')->addTag('container.excluded')->addArgument($iterator);
        $pass = new ResolveTaggedIteratorArgumentPass();
        $pass->process($builder);
        self::assertEquals([new Reference('a')], $iterator->getValues());
        $builder->removeDefinition('b');
        $pass->process($builder);
        self::assertSame([], $iterator->getValues());
    }

    public function testSetterCanChangeALaterRoot()
    {
        $builder = new ContainerBuilder();
        $builder->register('target')->addTag('work');
        $iterator = new TaggedIteratorArgument('work');
        $later = new Definition();
        $first = new class($iterator, $later) extends Definition {
            public function __construct(private TaggedIteratorArgument $iterator, private Definition $later)
            {
                parent::__construct();
            }

            public function setProperties(array $properties): static
            {
                $this->later->setArguments([$this->iterator]);

                return parent::setProperties($properties);
            }
        };
        $builder->setDefinition('first', $first);
        $builder->setDefinition('later', $later);
        (new ResolveTaggedIteratorArgumentPass())->process($builder);

        self::assertSame($iterator, $later->getArgument(0));
        self::assertEquals([new Reference('target')], $iterator->getValues());
    }

    public function testRemovedDefinitionIsReleasedBeforeClearingTheContainer()
    {
        $pass = new ResolveTaggedIteratorArgumentPass();
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        $builder->setDefinition('gone', new class($builder, $pass, $log) extends Definition {
            public function __construct(private ContainerBuilder $builder, private ResolveTaggedIteratorArgumentPass $pass, private ArrayObject $log)
            {
                parent::__construct();
            }

            public function setProperties(array $properties): static
            {
                $this->builder->removeDefinition('gone');

                return parent::setProperties($properties);
            }

            public function __destruct()
            {
                $this->log[] = $this->builder === (new ReflectionProperty($this->pass, 'container'))->getValue($this->pass);
            }
        });
        $pass->process($builder);
        self::assertSame([true], $log->getArrayCopy());
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
    }

    public function testCustomExclusionObservesTheLastOrdinaryRoot()
    {
        $pass = new ResolveTaggedIteratorArgumentPass();
        $builder = new ContainerBuilder();
        $builder->register('first')->addArgument(new TaggedIteratorArgument('missing'));
        $builder->register('042');
        $builder->register('ignored')->addTag('container.excluded');
        $last = new class($pass) extends Definition {
            public array $seen = [];

            public function __construct(private ResolveTaggedIteratorArgumentPass $pass)
            {
                parent::__construct();
            }

            public function hasTag(string $name): bool
            {
                if ('container.excluded' === $name) {
                    $this->seen[] = (new ReflectionProperty($this->pass, 'currentId'))->getValue($this->pass);
                }

                return parent::hasTag($name);
            }
        };
        $builder->setDefinition('last', $last);
        $pass->process($builder);

        self::assertSame(['042'], $last->seen);
        self::assertSame('last', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testInterruptedPassReleasesItsContainer()
    {
        $builder = new ContainerBuilder();
        $builder->register('failed')->addArgument(new class('work') extends TaggedIteratorArgument {
            public function getExclude(): array
            {
                throw new LogicException('interrupted');
            }
        });
        $pass = new ResolveTaggedIteratorArgumentPass();
        try {
            $pass->process($builder);
            self::fail('Expected interruption.');
        } catch (LogicException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }

        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        $builder->removeDefinition('failed');
        $builder->register('again');
        $pass->process($builder);
        self::assertSame('again', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }
}
