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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class ReferenceAnalysisTest extends TestCase
{
    public function testFactoryAndWithersKeepIdentityAndOrder()
    {
        $builder = new ContainerBuilder();
        $target = $builder->register('1');
        $builder->setAlias('01', '1');
        $builder->setAlias('alias', '01');
        $ref = new TypedReference('alias', 'T', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $next = new Reference('01');
        $root = $builder->register('root')
            ->setFactory([new Definition('F', [new IteratorArgument([$ref])]), 'create'])
            ->setArguments([['named' => $next], new Reference('missing')])
            ->setProperty('p', $next)
            ->addMethodCall('withFirst', [$ref], true)
            ->addMethodCall('between', [$next])
            ->addMethodCall('withLast', [$ref], true)
            ->addMethodCall('after', [$next])
            ->setConfigurator([$ref, 'configure']);
        $root->addArgument($root);

        foreach ([true, false] as $only) {
            (new AnalyzeServiceReferencesPass($only))->process($builder);
            $graph = $builder->getCompiler()->getServiceReferenceGraph();
            $edges = $graph->getNode('root')->getOutEdges();
            self::assertCount($only ? 6 : 8, $edges);
            foreach ($edges as $i => $edge) {
                $expected = [$ref, $next, $next, $ref, $next, $ref, $next, $ref][$i];
                self::assertSame($expected, $edge->getValue());
                self::assertSame($target, $edge->getDestNode()->getValue());
                self::assertSame($root, $edge->getSourceNode()->getValue());
                self::assertSame($i < 6, $edge->isReferencedByConstructor());
                self::assertSame(0 === $i, $edge->isFromMultiUseArgument());
                self::assertSame($expected === $ref, $edge->isWeak());
                self::assertFalse($edge->isLazy());
            }
        }
    }

    public function testNestedLazyArgumentsDoNotLeakToSiblings()
    {
        $builder = new ContainerBuilder();
        $builder->register('target')->setLazy(true);
        $ref = new Reference('target');
        $builder->register('root')->setArguments([
            new ServiceLocatorArgument(['key' => new ServiceClosureArgument($ref)]),
            new IteratorArgument([new Definition('Inner', [$ref]), $ref]),
            (new Definition('Other', [$ref]))->setFactory(['Closure', 'fromCallable']),
            $ref,
        ]);

        foreach ([true, false] as $proxy) {
            (new AnalyzeServiceReferencesPass(false, $proxy))->process($builder);
            $edges = $builder->getCompiler()->getServiceReferenceGraph()->getNode('root')->getOutEdges();
            self::assertSame([true, $proxy, true, true, $proxy], array_map(static fn ($e) => $e->isLazy(), $edges));
            self::assertSame([false, true, true, false, false], array_map(static fn ($e) => $e->isFromMultiUseArgument(), $edges));
        }
    }

    public function testCustomArgumentObservesThePrefixAndCanReplaceALaterTarget()
    {
        $builder = new ContainerBuilder();
        $builder->register('target');
        $builder->register('other');
        $builder->setAlias('alias', 'target');
        $arg = new class($builder) extends IteratorArgument {
            public int $seen = 0;
            public Definition $replacement;

            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct([]);
            }

            public function getValues(): array
            {
                $this->seen += count($this->builder->getCompiler()->getServiceReferenceGraph()->getNode('root')->getOutEdges());
                $this->replacement = $this->builder->register('other');

                return [];
            }
        };
        $builder->register('root')->setArguments([new Reference('alias'), $arg, new Reference('other')]);
        $builder->register('last')->setArguments([new Reference('other')]);

        (new AnalyzeServiceReferencesPass())->process($builder);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        self::assertSame(1, $arg->seen);
        self::assertCount(2, $graph->getNode('root')->getOutEdges());
        self::assertSame($arg->replacement, $graph->getNode('last')->getOutEdges()[0]->getDestNode()->getValue());
    }
}
