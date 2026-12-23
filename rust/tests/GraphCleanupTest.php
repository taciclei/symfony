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
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraph;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphNode;
use Symfony\Component\DependencyInjection\Reference;

final class GraphCleanupTest extends TestCase
{
    public function testSharedSnapshotsKeepObjectsAndReleaseLinksAcrossRepeatedPasses()
    {
        $graph = new ServiceReferenceGraph();
        $value = new stdClass();
        for ($i = 0; $i < 129; ++$i) {
            $graph->connect((string) $i, $value, '0', $value, new Reference('0'));
        }
        $snapshot = $graph->getNodes();
        $edges = $snapshot[0]->getInEdges();
        $weak = WeakReference::create($snapshot[128]);
        $graph->clear();
        $graph->clear();

        self::assertSame([], $graph->getNodes());
        self::assertSame([], $snapshot[0]->getInEdges());
        self::assertSame([], $snapshot[0]->getOutEdges());
        self::assertSame([], $snapshot[128]->getOutEdges());
        self::assertCount(129, $edges);
        self::assertSame($snapshot[128], $edges[128]->getSourceNode());
        self::assertSame($snapshot[0], $edges[128]->getDestNode());
        $graph->connect('128', $value, '0', $value);
        self::assertNotSame($snapshot[128], $graph->getNode('128'));
        unset($snapshot);
        self::assertNotNull($weak->get());
        unset($edges);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    public function testThrowingOutgoingReferenceKeepsTheIncomingListAndTheRemainingNodes()
    {
        $graph = new ServiceReferenceGraph();
        $error = new LogicException('outgoing');
        $graph->connect('first', null, 'second', null);
        $graph->connect('second', null, 'first', null, self::watch(static function () use ($error) {
            throw $error;
        }));
        $graph->connect('last', null, 'second', null);
        $nodes = $graph->getNodes();
        try {
            $graph->clear();
            self::fail('Expected an exception during the outgoing assignment.');
        } catch (LogicException $e) {
            self::assertSame($error, $e);
        }
        self::assertSame($nodes, $graph->getNodes());
        self::assertSame([], $nodes['first']->getInEdges());
        self::assertSame([], $nodes['second']->getOutEdges());
        self::assertCount(2, $nodes['second']->getInEdges());
        self::assertCount(1, $nodes['last']->getOutEdges());
        $graph->clear();
        self::assertSame([], $nodes['second']->getInEdges());
        self::assertSame([], $nodes['last']->getOutEdges());
    }

    public function testRecursiveExceptionReleasesTheCurrentNodeAfterTheSnapshot()
    {
        $graph = new ServiceReferenceGraph();
        $log = [];
        $value = static function (string $name) use (&$log) {
            return new class($name, $log) {
                public function __construct(private string $name, private array &$log)
                {
                }

                public function __destruct()
                {
                    $this->log[] = $this->name;
                }
            };
        };
        $graph->connect('a', $value('a'), 'b', $value('b'), self::watch(static function () use ($graph) {
            $graph->clear();

            throw new LogicException('reentrant');
        }));
        $graph->connect('c', $value('c'), 'd', $value('d'));
        try {
            $graph->clear();
            self::fail('Expected a recursive exception.');
        } catch (LogicException $e) {
            self::assertSame('reentrant', $e->getMessage());
        }
        self::assertSame(['a', 'c', 'd', 'b'], $log);
        self::assertSame([], $graph->getNodes());
    }

    public function testADestructorCanMakeALaterNodeLazy()
    {
        $graph = new ServiceReferenceGraph();
        $log = [];
        $graph->connect('a', null, 'b', null, self::watch(static function () use ($graph, &$log) {
            (new ReflectionClass(ServiceReferenceGraphNode::class))->resetAsLazyGhost($graph->getNode('c'), static function (ServiceReferenceGraphNode $node) use (&$log) {
                $log[] = 'initialized';
                $node->__construct('c', null);
            });
            $log[] = 'reset';
        }));
        $graph->connect('c', null, 'd', null);
        $graph->clear();
        self::assertSame(['reset', 'initialized'], $log);
        self::assertSame([], $graph->getNodes());
    }

    public function testAReentrantClearCanReplaceTheLiveMap()
    {
        $graph = new ServiceReferenceGraph();
        $seen = [];
        $graph->connect('a', null, 'b', null, self::watch(static function () use ($graph, &$seen, &$fresh) {
            $seen[] = array_keys($graph->getNodes());
            $graph->clear();
            $seen[] = $graph->getNodes();
            $graph->connect('b', null, 'new', null);
            $fresh = $graph->getNode('b');
        }));
        $graph->connect('b', null, 'c', null);
        $old = $graph->getNodes();
        $graph->clear();
        self::assertSame([['a', 'b', 'c'], []], $seen);
        self::assertSame([], $graph->getNodes());
        self::assertSame([], $old['c']->getInEdges());
        self::assertNotSame($old['b'], $fresh);
        self::assertCount(1, $fresh->getOutEdges());
    }

    public function testADestructorCanRebindBothTheCurrentAndALaterList()
    {
        $graph = new ServiceReferenceGraph();
        $graph->connect('a', null, 'b', null);
        $graph->connect('b', null, 'a', null, self::watch(static function () use ($graph, &$bound) {
            $bind = Closure::bind(static function ($node, &$list) {
                $list = $node->inEdges;
                $node->inEdges = &$list;
            }, null, ServiceReferenceGraphNode::class);
            $bind($graph->getNode('b'), $bound['b']);
            $bind($graph->getNode('c'), $bound['c']);
        }));
        $graph->connect('b', null, 'c', null);
        $graph->clear();
        self::assertSame(['b' => [], 'c' => []], $bound);
        self::assertSame([], $graph->getNodes());
    }

    public function testAListAttachedToAnInitiallyEmptyLaterNodeIsCleared()
    {
        $graph = new ServiceReferenceGraph();
        $graph->connect('a', null, 'b', null, self::watch(static function () use ($graph) {
            $graph->connect('late', null, 'new', null);
        }));
        $late = new ServiceReferenceGraphNode('late', null);
        (new ReflectionProperty($graph, 'nodes'))->setValue($graph, $graph->getNodes() + ['late' => $late]);
        $graph->clear();
        self::assertSame([], $late->getOutEdges());
        self::assertSame([], $graph->getNodes());
    }

    public function testAnOverrideSeesExactlyTheClearedPrefix()
    {
        $graph = new ServiceReferenceGraph();
        $graph->connect('a', null, 'b', null);
        $first = $graph->getNode('a');
        $last = $graph->getNode('b');
        $custom = new class('custom', $graph) extends ServiceReferenceGraphNode {
            public function clear(): void
            {
                $graph = $this->getValue();
                throw new LogicException(count($graph->getNode('a')->getOutEdges()).'/'.count($graph->getNode('b')->getInEdges()));
            }
        };
        (new ReflectionProperty($graph, 'nodes'))->setValue($graph, ['a' => $first, 'custom' => $custom, 'b' => $last]);
        try {
            $graph->clear();
            self::fail('The custom node must be called.');
        } catch (LogicException $e) {
            self::assertSame('0/1', $e->getMessage());
        }
        self::assertSame($custom, $graph->getNode('custom'));
        self::assertCount(1, $last->getInEdges());
    }

    public function testTheLastNodeLivesUntilTheMapWasReleased()
    {
        $graph = new ServiceReferenceGraph();
        $log = [];
        $value = new class($graph, $log) {
            public function __construct(private ServiceReferenceGraph $graph, private array &$log)
            {
            }

            public function __destruct()
            {
                $this->log[] = $this->graph->getNodes();
            }
        };
        $graph->connect('a', null, 'last', $value);
        unset($value);
        $graph->clear();
        self::assertSame([[]], $log);
    }

    private static function watch(Closure $release): Reference
    {
        return new class($release) extends Reference {
            public function __construct(private Closure $release)
            {
                parent::__construct('observed');
            }

            public function __destruct()
            {
                ($this->release)();
            }
        };
    }
}
