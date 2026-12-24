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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\TagDecoratorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

final class TagDecoratorsTest extends TestCase
{
    public function testScalarCopiesKeepDefaultsOrderAndSeparateWrites()
    {
        $builder = new ContainerBuilder();
        $builder->register('a')->addTag('group')->addTag('group');
        $builder->register('b')->addTag('group');
        $builder->register('c')->addTag('group')->addTag('container.excluded');
        $template = $builder->register('01', stdClass::class)->setShared(false)
            ->setArguments([['flag' => false]])->addTag('container.decoration_order', ['around' => ['a']])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group', 'priority' => -5, 'on_invalid' => 2]);
        $template->decorationPriority = 0;
        (new TagDecoratorPass())->process($builder);

        $a = $builder->getDefinition('.decorator.a.01');
        $b = $builder->getDefinition('.decorator.b.01');
        self::assertNotSame($a, $b);
        self::assertFalse($a->isShared());
        self::assertNull($a->decorationPriority);
        self::assertFalse($builder->hasDefinition('.decorator.c.01'));
        self::assertSame(['b', null, -5, 2], $b->getDecoratedService());
        self::assertSame(['container.decoration_order' => [['around' => ['a']], ['alias' => '01']]], $b->getTags());
        $a->replaceArgument(0, ['flag' => true])->clearTags();
        self::assertSame([['flag' => false]], $b->getArguments());
        self::assertSame($template->getArguments(), $b->getArguments());
        self::assertTrue($template->hasTag('container.excluded'));
        self::assertFalse($builder->hasDefinition('01'));
    }

    public function testSharedIdentitiesAreLocalToEachTarget()
    {
        $builder = new ContainerBuilder();
        $builder->register('a')->addTag('group');
        $builder->register('b')->addTag('group');
        $inner = new Definition(stdClass::class);
        $ref = new Reference('inner');
        $builder->register('template', stdClass::class)->setArguments([$inner, $inner, $ref, $ref])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group']);
        (new TagDecoratorPass())->process($builder);
        $a = $builder->getDefinition('.decorator.a.template')->getArguments();
        $b = $builder->getDefinition('.decorator.b.template')->getArguments();
        self::assertSame($a[0], $a[1]);
        self::assertSame($b[2], $b[3]);
        self::assertNotSame($a[0], $b[0]);
        self::assertNotSame($a[2], $b[2]);
        self::assertNotSame($inner, $a[0]);
        self::assertNotSame($ref, $a[2]);
    }

    public function testReferencesAreSeparatedBetweenClones()
    {
        $builder = new ContainerBuilder();
        $builder->register('a')->addTag('group');
        $builder->register('b')->addTag('group');
        $shared = 1;
        $builder->register('source', stdClass::class)->setArguments([&$shared, &$shared])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group']);
        (new TagDecoratorPass())->process($builder);
        $a = $builder->getDefinition('.decorator.a.source')->getArguments();
        $b = $builder->getDefinition('.decorator.b.source')->getArguments();
        $a[0] = 2;
        self::assertSame(2, $a[1]);
        self::assertSame([1, 1], $b);
        self::assertSame(1, $shared);
    }

    public function testLaterTagsSeeNewServicesAndUseTheFirstSnapshot()
    {
        $builder = new class extends ContainerBuilder {
            public function setDefinition(string $id, Definition $definition): Definition
            {
                if ('.decorator.a.template' === $id) {
                    $this->getDefinition('template')->setArguments(['mutated']);
                    $this->register('c')->addTag('later');
                    $definition->setArguments(['first']);
                }

                return parent::setDefinition($id, $definition);
            }
        };
        $builder->register('a')->addTag('group');
        $builder->register('b')->addTag('group');
        $builder->register('template', stdClass::class)->setArguments(['snapshot'])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group'])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'later']);
        (new TagDecoratorPass())->process($builder);
        self::assertSame(['first'], $builder->getDefinition('.decorator.a.template')->getArguments());
        self::assertSame(['snapshot'], $builder->getDefinition('.decorator.b.template')->getArguments());
        self::assertSame(['snapshot'], $builder->getDefinition('.decorator.c.template')->getArguments());
    }

    public function testMissingTagFailsAfterPriorCopies()
    {
        $builder = new ContainerBuilder();
        $builder->register('a')->addTag('tag');
        $builder->register('template', stdClass::class)
            ->addResourceTag('container.tag_decorator', [])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => '0'])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'absent', 'on_invalid' => ContainerInterface::IGNORE_ON_INVALID_REFERENCE])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'tag'])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'missing']);

        try {
            (new TagDecoratorPass())->process($builder);
            self::fail('A missing tag should stop the pass.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('missing', $e->getId());
            self::assertSame('template', $e->getSourceId());
        }
        self::assertTrue($builder->hasDefinition('template'));
        self::assertTrue($builder->hasDefinition('.decorator.a.template'));
    }

    public function testEmptyMatchesPreserveSerializationAndStrictBehavior()
    {
        foreach ([3 => false, 2 => true, 0 => true, '01' => true] as $behavior => $serialized) {
            $builder = new ContainerBuilder();
            $builder->register('template', stdClass::class)->setArguments([new TagDecoratorSerializationProbe()])
                ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'none', 'on_invalid' => $behavior]);

            try {
                (new TagDecoratorPass())->process($builder);
                self::assertFalse($serialized);
            } catch (LogicException $e) {
                self::assertTrue($serialized);
                self::assertSame('snapshot', $e->getMessage());
            }
            self::assertSame($serialized, $builder->hasDefinition('template'));
        }
    }

    public function testChildDefinitionsRemainDistinctAcrossRepeatedTargets()
    {
        $builder = new ContainerBuilder();
        $builder->register('1')->addTag('group');
        $builder->register('2')->addTag('group');
        $builder->setDefinition('source', new ChildDefinition('parent'))->setClass(stdClass::class)
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group', 'priority' => 2])
            ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group', 'priority' => 4]);
        (new TagDecoratorPass())->process($builder);
        $one = $builder->getDefinition('.decorator.1.source');
        $two = $builder->getDefinition('.decorator.2.source');
        self::assertInstanceOf(ChildDefinition::class, $one);
        self::assertNotSame($one, $two);
        self::assertSame('parent', $one->getParent());
        self::assertSame(['2', null, 4], $two->getDecoratedService());
    }
}

final class TagDecoratorSerializationProbe
{
    public function __serialize(): array
    {
        throw new LogicException('snapshot');
    }
}
