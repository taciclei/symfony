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
use Symfony\Component\DependencyInjection\Compiler\CheckCircularReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphEdge;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;

final class ReferenceCyclesTest extends TestCase
{
    public function testFirstCycleUsesTheRepeatedSuffixAndOriginalIds()
    {
        $builder = new ContainerBuilder();
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $graph->connect('prefix', true, '01', true);
        $graph->connect('01', true, '1', true);
        $graph->connect('1', true, '01', true);
        $graph->connect('prefix', true, 'prefix', true);

        try {
            (new CheckCircularReferencesPass())->process($builder);
            self::fail('Missing cycle.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame('01', $e->getServiceId());
            self::assertSame(['01', '1', '01'], $e->getPath());
        }
    }

    public function testWeakAndLazyReferencesAreRevisitedByConcreteEdges()
    {
        $builder = new ContainerBuilder();
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $graph->connect('root', true, 'left', true, weak: true);
        $graph->connect('root', true, 'right', true, lazy: true);
        $graph->connect('root', true, 'left', true);
        $graph->connect('left', true, 'right', true);
        $graph->connect('right', true, 'left', true);
        try {
            (new CheckCircularReferencesPass())->process($builder);
            self::fail('Missing deferred cycle.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame(['left', 'right', 'left'], $e->getPath());
        }
    }

    public function testReusedPassRemembersDeferredNodesAfterClearingTheGraph()
    {
        $builder = new ContainerBuilder();
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $pass = new CheckCircularReferencesPass();
        $graph->connect('a', true, 'b', true, lazy: true);
        $pass->process($builder);
        $graph->clear();
        $graph->connect('b', null, 'b', null, weak: true);
        $pass->process($builder);

        $this->expectException(ServiceCircularReferenceException::class);
        (new CheckCircularReferencesPass())->process($builder);
    }

    public function testReplacedDestinationRetainsItsOriginalEdges()
    {
        $builder = new ContainerBuilder();
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $graph->connect('a', true, 'b', true);
        $graph->connect('b', true, 'a', true);
        $graph->connect('b', false, 'other', true);

        $this->expectException(ServiceCircularReferenceException::class);
        $this->expectExceptionMessage('path: "a -> b -> a"');
        (new CheckCircularReferencesPass())->process($builder);
    }

    public function testOverriddenEdgeIsReadOnceAndCanThrow()
    {
        $builder = new ContainerBuilder();
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $graph->connect('a', true, 'b', true);
        $root = $graph->getNode('a');
        $edge = new class($root, new ServiceReferenceGraphNode('custom', true)) extends ServiceReferenceGraphEdge {
            public int $reads = 0;

            public function getDestNode(): ServiceReferenceGraphNode
            {
                ++$this->reads;

                throw new LogicException('Custom destination.');
            }
        };
        $root->addOutEdge($edge);
        try {
            (new CheckCircularReferencesPass())->process($builder);
            self::fail('Missing custom getter.');
        } catch (LogicException $e) {
            self::assertSame('Custom destination.', $e->getMessage());
            self::assertSame(1, $edge->reads);
        }
    }
}
