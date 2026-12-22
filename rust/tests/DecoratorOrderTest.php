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
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

final class DecoratorOrderTest extends TestCase
{
    public function testEqualPrioritiesKeepRegistrationOrderAfterADeletion()
    {
        $builder = new ContainerBuilder();
        $base = $builder->register('source')->setPublic(true);
        $builder->register('z')->setDecoratedService('source', null, 5);
        $builder->register('old');
        $builder->register('a')->setDecoratedService('source', null, 5);
        $builder->removeDefinition('old');
        $builder->register('m')->setDecoratedService('source', null, 5);
        (new DecoratorServicePass())->process($builder);
        self::assertSame($base, $builder->getDefinition('z.inner'));
        self::assertSame('z', (string) $builder->getAlias('a.inner'));
        self::assertSame('a', (string) $builder->getAlias('m.inner'));
        self::assertSame('m', (string) $builder->getAlias('source'));
        self::assertTrue($builder->getAlias('source')->isPublic());
    }

    public function testFullSignedPriorityRangeAndExplicitInnerNames()
    {
        $builder = new ContainerBuilder();
        $base = $builder->register('source');
        $last = $builder->register('last')->setDecoratedService('source', 'previous', \PHP_INT_MIN);
        $first = $builder->register('first')->setDecoratedService('source', 'origin', \PHP_INT_MAX);
        $builder->register('middle')->setDecoratedService('source');
        (new DecoratorServicePass())->process($builder);
        self::assertSame($base, $builder->getDefinition('origin'));
        self::assertSame('first', (string) $builder->getAlias('middle.inner'));
        self::assertSame('middle', (string) $builder->getAlias('previous'));
        self::assertSame(\PHP_INT_MAX, $first->decorationPriority);
        self::assertSame(\PHP_INT_MIN, $last->decorationPriority);
    }

    public function testExceptionLeavesOnlyEarlierDecoratorsApplied()
    {
        $builder = new ContainerBuilder();
        $builder->register('source');
        $late = $builder->register('late')->setDecoratedService('source', null, -1);
        $invalid = $builder->register('invalid')->setDecoratedService('not.found');
        $builder->register('early')->setDecoratedService('source', null, 1);
        try {
            (new DecoratorServicePass())->process($builder);
            self::fail('Expected a missing decorated service.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('not.found', $e->getId());
        }
        self::assertSame('early', (string) $builder->getAlias('source'));
        self::assertNull($invalid->getDecoratedService());
        self::assertSame(['source', null, -1], $late->getDecoratedService());
    }

    public function testPriorityIsCapturedBeforeLaterDefinitionsAreRead()
    {
        $builder = new ContainerBuilder();
        $base = $builder->register('source');
        $early = $builder->register('early')->setDecoratedService('source', null, 2);
        $builder->setDefinition('observer', new class($early) extends Definition {
            public function __construct(private Definition $early)
            {
                parent::__construct();
            }

            public function getDecoratedService(): ?array
            {
                $this->early->setDecoratedService('source', null, -1);

                return null;
            }
        });
        $builder->register('late')->setDecoratedService('source');
        (new DecoratorServicePass())->process($builder);
        self::assertSame($base, $builder->getDefinition('early.inner'));
        self::assertSame(-1, $early->decorationPriority);
        self::assertSame('late', (string) $builder->getAlias('source'));
    }

    public function testContainerParameterAccessCanChangeTheTarget()
    {
        $builder = new class extends ContainerBuilder {
            public function hasParameter(string $name): bool
            {
                if ('container.behavior_describing_tags' === $name) {
                    $this->getDefinition('decorator')->setDecoratedService('new');
                }

                return parent::hasParameter($name);
            }
        };
        $original = $builder->register('old');
        $replacement = $builder->register('new');
        $builder->register('decorator')->setDecoratedService('old');
        (new DecoratorServicePass())->process($builder);
        self::assertSame($original, $builder->getDefinition('old'));
        self::assertSame($replacement, $builder->getDefinition('decorator.inner'));
        self::assertSame('decorator', (string) $builder->getAlias('new'));
    }

    public function testTagConstraintsCanReorderTiedDecorators()
    {
        $builder = new ContainerBuilder();
        $base = $builder->register('source');
        $builder->register('outer')->setDecoratedService('source');
        $inner = $builder->register('inner')->setDecoratedService('source')
            ->addTag('container.decoration_order', ['within' => ['outer']]);
        (new DecoratorServicePass())->process($builder);
        self::assertSame($base, $builder->getDefinition('inner.inner'));
        self::assertSame('outer', (string) $builder->getAlias('source'));
        self::assertFalse($inner->hasTag('container.decoration_order'));
    }

    public function testNestedDecorationDelaysTagTransfer()
    {
        $builder = new ContainerBuilder();
        $builder->register('source')->addTag('role');
        $builder->register('inner')->setDecoratedService('source');
        $builder->register('wrapped')->setDecoratedService('inner', null, 12);
        $outer = $builder->register('outer')->setDecoratedService('source', null, -2);
        (new DecoratorServicePass())->process($builder);
        self::assertTrue($outer->hasTag('role'));
        self::assertFalse($builder->getDefinition('wrapped')->hasTag('role'));
        self::assertSame('wrapped', (string) $builder->getAlias('inner'));
    }

    public function testGenericInnerArgumentsKeepTheirInvalidBehavior()
    {
        $builder = new ContainerBuilder();
        $builder->register('source');
        $decorator = $builder->register('decorator')->setDecoratedService('source', 'hidden')
            ->setArguments([[new Reference('.inner', ContainerInterface::NULL_ON_INVALID_REFERENCE)]]);
        (new DecoratorServicePass())->process($builder);
        $reference = $decorator->getArgument(0)[0];
        self::assertSame('hidden', (string) $reference);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $reference->getInvalidBehavior());
    }

    public function testReusedPassReadsOnlyTheCurrentContainer()
    {
        $pass = new DecoratorServicePass();
        foreach (['shop', 'catalog'] as $id) {
            $builder = new ContainerBuilder();
            $base = $builder->register($id);
            $builder->register('wrap')->setDecoratedService($id);
            $pass->process($builder);
            self::assertSame($base, $builder->getDefinition('wrap.inner'));
            self::assertSame('wrap', (string) $builder->getAlias($id));
        }
    }

    public function testUntaggedDefinitionsStillRunCustomAccessors()
    {
        $builder = new ContainerBuilder();
        $item = new class extends Definition {
            public int $reads = 0;

            public function getDecoratedService(): ?array
            {
                ++$this->reads;

                return parent::getDecoratedService();
            }
        };
        $builder->setDefinition('plain', $item);
        (new DecoratorServicePass())->process($builder);
        self::assertSame(1, $item->reads);
    }
}
