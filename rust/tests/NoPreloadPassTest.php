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
use Symfony\Component\DependencyInjection\Compiler\ResolveNoPreloadPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class NoPreloadPassTest extends TestCase
{
    private const TAG = 'container.no_preload';
    private const TEMPORARY = '.container.do_preload';

    public function testPublicAliasReachesACycleButDoesNotFollowAnotherAlias()
    {
        $builder = new ContainerBuilder();
        $first = $builder->register('1')->addArgument(new Reference('002'));
        $second = $builder->register('002')->addArgument(new Reference('1'));
        $hidden = $builder->register('hidden');
        $builder->setAlias('root', '1')->setPublic(true);
        $builder->setAlias('intermediate', 'hidden');
        $builder->setAlias('indirect', 'intermediate')->setPublic(true);

        (new ResolveNoPreloadPass())->process($builder);

        self::assertSame([], $first->getTags());
        self::assertSame([], $second->getTags());
        self::assertSame([[]], $hidden->getTag(self::TAG));
    }

    public function testExplicitTagStopsTraversalAndIsAppendedOnEveryPass()
    {
        $builder = new ContainerBuilder();
        $blocked = $builder->register('blocked')->setPublic(true)->addTag(self::TAG, ['key' => 1])->addArgument(new Reference('unused'));
        $unused = $builder->register('unused');
        $pass = new ResolveNoPreloadPass();

        $pass->process($builder);
        $pass->process($builder);

        self::assertSame([['key' => 1], [], []], $blocked->getTag(self::TAG));
        self::assertSame([[], []], $unused->getTag(self::TAG));
        self::assertFalse($unused->hasTag(self::TEMPORARY));
    }

    public function testNestedDefinitionsRespectLocalBarriersAndWeakEdges()
    {
        $builder = new ContainerBuilder();
        $reachable = $builder->register('live');
        $blocked = $builder->register('blocked');
        $weak = $builder->register('weak');
        $inner = (new Definition(null, [new Reference('blocked')]))->addTag(self::TAG);
        $builder->register('main')->setPublic(true)->addTag('container.excluded')
            ->addMethodCall('run', [new IteratorArgument([new Definition(null, [new Reference('live')]), $inner])])
            ->setProperties(['weak' => new Reference('weak', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)]);

        (new ResolveNoPreloadPass())->process($builder);

        self::assertSame([], $reachable->getTags());
        self::assertSame([[]], $blocked->getTag(self::TAG));
        self::assertSame([[]], $weak->getTag(self::TAG));
        self::assertSame([[]], $inner->getTag(self::TAG));
    }

    public function testErrorsAndDeprecationsLeaveTagsAloneAndStopTraversal()
    {
        $builder = new ContainerBuilder();
        $old = $builder->register('old')->setPublic(true)->setDeprecated('example/app', '1.0', '%service_id% is old.')->addArgument(new Reference('first'));
        $invalid = $builder->register('invalid')->setPublic(true)->addArgument(new Reference('second'));
        $invalid->addError(static fn () => throw new LogicException('The error should stay lazy.'));
        $first = $builder->register('first');
        $second = $builder->register('second');

        (new ResolveNoPreloadPass())->process($builder);

        self::assertSame([], $old->getTags());
        self::assertSame([], $invalid->getTags());
        self::assertTrue($first->hasTag(self::TAG));
        self::assertTrue($second->hasTag(self::TAG));
    }

    public function testExistingMarkerIsClearedBeforeTheNextDefinition()
    {
        $builder = new ContainerBuilder();
        $first = $builder->register('first');
        $second = $builder->register('second');
        $first->addTag(self::TEMPORARY, [new class($second) {
            public function __construct(private Definition $next)
            {
            }

            public function __destruct()
            {
                $this->next->addTag('.container.do_preload');
            }
        }]);

        (new ResolveNoPreloadPass())->process($builder);

        self::assertSame([], $first->getTags());
        self::assertSame([], $second->getTags());
    }

    public function testTwoIdsCanShareOneDefinition()
    {
        $builder = new ContainerBuilder();
        $shared = $builder->register('first')->setPublic(true);
        $builder->setDefinition('second', $shared);
        (new ResolveNoPreloadPass())->process($builder);

        self::assertSame([self::TAG => [[]]], $shared->getTags());
    }

    public function testFailureClearsBothQueuesAndTheContainer()
    {
        $builder = new ContainerBuilder();
        $builder->register('entry')->setPublic(true);
        $broken = new class extends Definition {
            public function hasErrors(): bool
            {
                throw new LogicException('interrupted');
            }
        };
        $builder->setDefinition('failure', $broken->setPublic(true));
        $pass = new ResolveNoPreloadPass();
        try {
            $pass->process($builder);
            self::fail('The definition must be consulted.');
        } catch (LogicException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        self::assertSame([], (new ReflectionProperty($pass, 'resolvedIds'))->getValue($pass));
        self::assertSame([], (new ReflectionProperty($pass, 'pendingIds'))->getValue($pass));
        $builder->removeDefinition('failure');
        $pass->process($builder);
        self::assertSame([], $builder->getDefinition('entry')->getTags());
    }
}
