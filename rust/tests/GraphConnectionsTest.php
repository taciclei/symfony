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
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraph;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphEdge;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class GraphConnectionsTest extends TestCase
{
    public function testNumericIdsAliasesAndRepeatedEdgesKeepTheirOrder()
    {
        $builder = new ContainerBuilder();
        $owner = $builder->register('0');
        $other = $builder->register('00')->setLazy(true);
        $alias = $builder->setAlias('alias', '00');
        $typed = new TypedReference('alias', 'Item', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $owner->addArgument($self = new Reference('0'));
        $owner->addArgument(new IteratorArgument([$typed, $typed]));
        $owner->addArgument(new Reference('missing'));
        $owner->addMethodCall('load', [$next = new Reference('00')]);

        (new AnalyzeServiceReferencesPass())->process($builder);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        self::assertSame(['alias', '00', 0], array_keys($graph->getNodes()));
        self::assertSame($alias, $graph->getNode('alias')->getValue());
        $source = $graph->getNode('0');
        $dest = $graph->getNode('00');
        self::assertSame('0', $source->getId());
        self::assertSame($owner, $source->getValue());
        self::assertSame($other, $dest->getValue());
        $edges = $source->getOutEdges();
        self::assertCount(4, $edges);
        self::assertSame([$edges[0]], $source->getInEdges());
        self::assertSame($self, $edges[0]->getValue());
        self::assertNotSame($edges[1], $edges[2]);
        self::assertSame([$graph->getNode('alias')->getOutEdges()[0], $edges[1], $edges[2], $edges[3]], $dest->getInEdges());
        foreach ($edges as $i => $edge) {
            self::assertSame($source, $edge->getSourceNode());
            self::assertSame($i ? $dest : $source, $edge->getDestNode());
            self::assertSame([$self, $typed, $typed, $next][$i], $edge->getValue());
            self::assertSame($i > 0, $edge->isLazy());
            self::assertSame(1 === $i || 2 === $i, $edge->isWeak());
            self::assertSame(1 === $i || 2 === $i, $edge->isFromMultiUseArgument());
            self::assertSame($i < 3, $edge->isReferencedByConstructor());
            self::assertFalse($edge->isFromExpression());
        }
    }

    public function testSnapshotsSurviveGrowthAndGraphClear()
    {
        [$graph, $root, $target, $process] = self::fixture();
        $graph->connect('source', $root, 'target', $target);
        $before = $graph->getNodes();
        $source = $before['source'];
        $out = $source->getOutEdges();
        $in = $before['target']->getInEdges();
        $process();
        self::assertSame(['source', 'target'], array_keys($before));
        self::assertSame($source, $graph->getNode('source'));
        self::assertCount(130, $graph->getNodes());
        self::assertCount(131, $source->getOutEdges());
        self::assertCount(3, $before['target']->getInEdges());
        self::assertSame([$out[0]], $in);
        self::assertCount(1, $out);
        $all = $source->getOutEdges();
        self::assertSame($all[130], $before['target']->getInEdges()[2]);
        $graph->clear();
        self::assertSame([], $graph->getNodes());
        self::assertSame([], $source->getOutEdges());
        self::assertSame([], $before['target']->getInEdges());
        self::assertSame($source, $all[130]->getSourceNode());
        self::assertSame($before['target'], $all[130]->getDestNode());
    }

    public function testReplacingANodeKeepsItsExistingEdgesAlive()
    {
        [$graph, $root, $target, $process] = self::fixture();
        $graph->connect('previous', null, 'target', clone $target);
        $old = $graph->getNode('target');
        $process();
        $node = $graph->getNode('target');
        self::assertNotSame($old, $node);
        self::assertSame($target, $node->getValue());
        self::assertSame($old, $graph->getNode('previous')->getOutEdges()[0]->getDestNode());
        self::assertCount(1, $old->getInEdges());
        self::assertCount(2, $node->getInEdges());
        self::assertCount(130, $graph->getNode('source')->getOutEdges());
    }

    public function testLateCustomNodeSeesExactlyThePrefixBeforeThrowing()
    {
        [$graph, $root, $target, $process, $builder] = self::fixture();
        $custom = new class('id.127', $builder->getDefinition('id.127')) extends ServiceReferenceGraphNode {
            public function addInEdge(ServiceReferenceGraphEdge $edge): void
            {
                throw new LogicException('prefix '.count($edge->getSourceNode()->getOutEdges()));
            }
        };
        (new ReflectionProperty($graph, 'nodes'))->setValue($graph, ['id.127' => $custom]);
        try {
            $process();
            self::fail('Missing callback.');
        } catch (LogicException $e) {
            self::assertSame('prefix 129', $e->getMessage());
        }
        self::assertSame([], $custom->getInEdges());
        self::assertCount(1, $graph->getNode('target')->getInEdges());
        self::assertCount(129, $graph->getNode('source')->getOutEdges());
    }

    public function testAFullIncomingListThrowsAfterAddingTheOutgoingEdge()
    {
        [$graph, $root, $target, $process] = self::fixture();
        $graph->connect('source', $root, 'target', $target);
        $source = $graph->getNode('source');
        $dest = $graph->getNode('target');
        $max = [\PHP_INT_MAX => $dest->getInEdges()[0]];
        (new ReflectionProperty($dest, 'inEdges'))->setValue($dest, $max);
        try {
            $process();
            self::fail('An occupied last index must stop the connection.');
        } catch (Error $e) {
            self::assertStringContainsString('next element', $e->getMessage());
        }
        self::assertSame($max, $dest->getInEdges());
        self::assertCount(2, $source->getOutEdges());
        self::assertSame($dest, $source->getOutEdges()[1]->getDestNode());
        self::assertFalse($graph->hasNode('id.0'));
    }

    public function testLazyNodesInitializeOnceInTraversalOrder()
    {
        [$graph, $root, $target, $process, $builder] = self::fixture();
        $seen = [];
        $late = (new ReflectionClass(ServiceReferenceGraphNode::class))->newLazyGhost(static function (ServiceReferenceGraphNode $node) use ($graph, $builder, &$seen): void {
            $seen[] = count($graph->getNode('source')->getOutEdges());
            $node->__construct('id.2', $builder->getDefinition('id.2'));
        });
        (new ReflectionProperty($graph, 'nodes'))->setValue($graph, ['id.2' => $late]);
        $process();
        self::assertSame([3], $seen);
        self::assertSame($late, $graph->getNode('id.2'));
        self::assertSame($late->getInEdges()[0], $graph->getNode('source')->getOutEdges()[3]);
        self::assertCount(130, $graph->getNode('source')->getOutEdges());
    }

    public function testAnOverriddenGraphReceivesEveryCall()
    {
        $graph = new class extends ServiceReferenceGraph {
            public int $calls = 0;

            public function connect(?string $sourceId, mixed $sourceValue, ?string $destId, mixed $destValue = null, ?Reference $reference = null, bool $lazy = false, bool $weak = false, bool $byConstructor = false, bool $byMultiUseArgument = false, bool $fromExpression = false): void
            {
                ++$this->calls;
                parent::connect(...func_get_args());
            }
        };
        [, , , $process] = self::fixture($graph);
        $process();
        self::assertSame(130, $graph->calls);
        self::assertCount(130, $graph->getNode('source')->getOutEdges());
    }

    public function testReanalysisReleasesOldCyclesAndHonoursChanges()
    {
        $builder = new ContainerBuilder();
        $root = $builder->register('a')->addArgument(new Reference('b'));
        $builder->register('b')->addArgument(new Reference('a'));
        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $old = WeakReference::create($graph->getNode('a'));
        $edge = WeakReference::create($graph->getNode('b')->getInEdges()[0]);
        $root->setArguments([new Reference('a')]);
        $pass->process($builder);
        gc_collect_cycles();
        self::assertNull($old->get());
        self::assertNull($edge->get());
        self::assertCount(2, $graph->getNode('a')->getInEdges());
        self::assertSame([], $graph->getNode('b')->getInEdges());
        $weak = WeakReference::create($graph->getNode('a'));
        unset($graph, $builder, $pass);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    private static function fixture(?ServiceReferenceGraph $graph = null): array
    {
        $builder = new ContainerBuilder();
        $root = $builder->register('source')->addArgument($ref = new Reference('target'));
        $target = $builder->register('target');
        for ($i = 0; $i < 128; ++$i) {
            $builder->register('id.'.$i);
            $root->addArgument(new Reference('id.'.$i));
        }
        $root->addArgument($ref);
        $graph ??= $builder->getCompiler()->getServiceReferenceGraph();
        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $graph->clear();
        foreach (['graph' => $graph, 'definitions' => $builder->getDefinitions(), 'aliases' => [], 'currentId' => 'source', 'container' => $builder] as $field => $value) {
            (new ReflectionProperty($pass, $field))->setValue($pass, $value);
        }
        $process = (new ReflectionMethod($pass, 'processValue'))->getClosure($pass);

        return [$graph, $root, $target, static fn () => $process($root, true), $builder];
    }
}
