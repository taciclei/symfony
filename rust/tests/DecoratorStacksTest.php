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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveDecoratorStackPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class DecoratorStacksTest extends TestCase
{
    private function stack(array $layers): ChildDefinition
    {
        return (new ChildDefinition(''))->addTag('container.stack')->setArguments($layers);
    }

    public function testRepeatedParentsAndMixedKeysKeepTheirInsertionOrder()
    {
        $container = new ContainerBuilder();
        $container->setDefinition('top', $this->stack([
            'first' => new Reference('middle'),
            -3 => new Alias('middle'),
            '01' => new TypedReference('leaf', stdClass::class),
        ]));
        $container->setDefinition('middle', $this->stack(['a' => new Definition(), 12 => new Definition()]));

        (new ResolveDecoratorStackPass())->process($container);
        $keys = array_values(array_filter(array_keys($container->getDefinitions()), static fn ($id) => str_starts_with($id, '.top.')));
        self::assertSame(['.top.01leaf', '.top.-3.middle.12', '.top.-3.middle.a', '.top.first.middle.12', '.top.first.middle.a'], $keys);
        self::assertSame('.top.first.middle.a', (string) $container->getAlias('top'));
        self::assertSame('.middle.a', $container->getDefinition('.top.first.middle.a')->getParent());
        self::assertNotSame($container->getDefinition('.top.first.middle.a'), $container->getDefinition('.top.-3.middle.a'));
        self::assertSame('leaf', $container->getDefinition('.top.01leaf')->getParent());
        self::assertSame(['.top.01leaf', null, 0], $container->getDefinition('.top.-3.middle.a')->getDecoratedService());
    }

    public function testInlineObjectsRetainIdentityAndAliasMetadata()
    {
        $container = new ContainerBuilder();
        $first = (new Definition())->setPublic(true)->addTag('before');
        $last = new ChildDefinition('ordinary');
        $container->setDefinition('stack', $this->stack([$first, $last])
            ->setPublic(true)
            ->setDeprecated('pkg', '1.0', 'Use another service instead of "%service_id%".')
        );
        (new ResolveDecoratorStackPass())->process($container);
        self::assertSame($first, $container->getDefinition('.stack.0'));
        self::assertSame($last, $container->getDefinition('.stack.1'));
        self::assertFalse($first->isPublic());
        self::assertSame([], $first->getTags());
        self::assertSame(['.stack.1', null, 0], $first->getDecoratedService());
        self::assertNull($last->getDecoratedService());
        $alias = $container->getAlias('stack');
        self::assertTrue($alias->isPublic());
        self::assertSame('Use another service instead of "stack".', $alias->getDeprecation('stack')['message']);
    }

    public function testOnlyTheFirstChildInheritsOverrides()
    {
        $container = new ContainerBuilder();
        $child = (new ChildDefinition('inner'))->setProperty('flag', true);
        $container->setDefinition('outer', $this->stack([$child]));
        $container->setDefinition('inner', $this->stack([new Definition(), new Definition()]));
        (new ResolveDecoratorStackPass())->process($container);
        $copy = $container->getDefinition('.outer.0.inner.0');
        self::assertNotSame($child, $copy);
        self::assertSame('inner', $child->getParent());
        self::assertSame('.inner.0', $copy->getParent());
        self::assertSame(['flag' => true], $copy->getProperties());
        self::assertSame([], $container->getDefinition('.outer.0.inner.1')->getProperties());
    }

    public function testCycleReportsOnlyTheRepeatedPath()
    {
        $container = new ContainerBuilder();
        $container->setDefinition('entry', $this->stack([new Reference('outside'), new Reference('01')]));
        $container->setDefinition('01', $this->stack([new Alias('1')]));
        $container->setDefinition('1', $this->stack([new Reference('01')]));
        try {
            (new ResolveDecoratorStackPass())->process($container);
            self::fail('A repeated stack should fail.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame('01', $e->getServiceId());
            self::assertSame(['01', '1', '01'], $e->getPath());
        }
        self::assertFalse($container->hasAlias('entry'));
    }

    public function testCustomTagReaderCanAddALaterStack()
    {
        $container = new ContainerBuilder();
        $later = (new ChildDefinition(''))->setArguments([new Definition()]);
        $first = new class($later) extends Definition {
            public int $calls = 0;

            public function __construct(private ChildDefinition $later)
            {
            }

            public function hasTag(string $name): bool
            {
                ++$this->calls;
                $this->later->addTag($name);

                return false;
            }
        };
        $container->setDefinition('first', $first);
        $container->setDefinition('later', $later);
        (new ResolveDecoratorStackPass())->process($container);
        self::assertSame(1, $first->calls);
        self::assertSame('.later.0', (string) $container->getAlias('later'));
    }

    public function testCustomReferenceIsReadOnceAndCanChangeTheNextReference()
    {
        $next = new class('original') extends Reference {
            public string $target = 'original';

            public function __toString(): string
            {
                return $this->target;
            }
        };
        $first = new class($next) extends Reference {
            public int $calls = 0;

            public function __construct(private Reference $next)
            {
                parent::__construct('first');
            }

            public function __toString(): string
            {
                ++$this->calls;
                $this->next->target = 'changed';

                return parent::__toString();
            }
        };
        $container = new ContainerBuilder();
        $container->setDefinition('stack', $this->stack([$first, $next]));
        (new ResolveDecoratorStackPass())->process($container);
        self::assertSame(1, $first->calls);
        self::assertSame('changed', $container->getDefinition('.stack.1changed')->getParent());
    }

    public function testKeyCollisionUsesLastAssignmentAsTheDecorationTarget()
    {
        $container = new ContainerBuilder();
        $last = new Definition();
        $container->setDefinition('s', $this->stack(['ab' => new Definition(), 'last' => $last, 'a' => new Alias('b')]));
        (new ResolveDecoratorStackPass())->process($container);
        self::assertSame('b', $container->getDefinition('.s.ab')->getParent());
        self::assertSame(['.s.ab', null, 0], $container->getDefinition('.s.ab')->getDecoratedService());
        self::assertNull($last->getDecoratedService());
        self::assertSame('.s.ab', (string) $container->getAlias('s'));
    }

    public function testLazyMembersAreInitializedInOrder()
    {
        $seen = [];
        $builder = new ContainerBuilder();
        $members = [];
        foreach (['a', 'b'] as $label) {
            $members[] = (new ReflectionClass(Definition::class))->newLazyGhost(static function (Definition $definition) use ($label, &$seen) {
                $seen[] = $label;
                $definition->setClass(stdClass::class);
            });
        }
        $builder->setDefinition('stack', $this->stack($members));
        (new ResolveDecoratorStackPass())->process($builder);
        self::assertSame(['a', 'b'], $seen);
        self::assertSame($members[1], $builder->getDefinition('.stack.1'));
    }

    public function testEmptyStackIsReportedBeforeResolvingAnyAliases()
    {
        $container = new ContainerBuilder();
        $container->setDefinition('first', $this->stack([new Definition()]));
        $container->setDefinition('empty', $this->stack([]));
        try {
            (new ResolveDecoratorStackPass())->process($container);
            self::fail('An empty decorator stack must fail during collection.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid service "empty": the stack of decorators is empty.', $e->getMessage());
        }
        self::assertFalse($container->hasAlias('first'));
        self::assertTrue($container->hasDefinition('first'));
    }

    public function testInvalidMemberPreservesEarlierAlias()
    {
        $container = new ContainerBuilder();
        $container->setDefinition('first', $this->stack([new Definition()]));
        $container->setDefinition('other', $this->stack([new Definition(), 42]));
        try {
            (new ResolveDecoratorStackPass())->process($container);
            self::fail('An integer cannot be a decorator.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid service "other": unexpected value of type "int" found in the stack of decorators.', $e->getMessage());
        }
        self::assertSame('.first.0', (string) $container->getAlias('first'));
        self::assertFalse($container->hasAlias('other'));
    }
}
