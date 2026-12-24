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
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class GraphAliasesTest extends TestCase
{
    public function testChainsKeepInsertionOrderAndTargetIdentityAcrossPasses()
    {
        $builder = new ContainerBuilder();
        $target = $builder->register('42')->setLazy(true);
        $other = $builder->register('042');
        $shared = $builder->setAlias('first', '0')->setDeprecated('app', '1.0', '');
        $builder->setAlias('discard', '42');
        $builder->setAlias('absent', 'missing');
        $builder->setAlias('0', '-3');
        $builder->setAlias('00', '042');
        $builder->setAlias('-3', '42');
        $builder->setAlias('again', $shared);
        $builder->setAlias('ignored', 'absent');
        $builder->removeAlias('discard');
        $builder->register('consumer')->addArgument($reference = new Reference('first'));

        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $original = $graph->getNodes();
        self::assertSame(['first', 42, 0, '00', '042', -3, 'again', 'consumer'], array_keys($original));
        self::assertSame($target, $original[42]->getValue());
        self::assertSame($other, $original['042']->getValue());
        self::assertSame($shared, $original['again']->getValue());
        $in = $original[42]->getInEdges();
        self::assertCount(5, $in);
        foreach (['first', '0', '-3', 'again'] as $i => $id) {
            $edge = $in[$i];
            self::assertSame($id, $edge->getSourceNode()->getId());
            self::assertSame([$edge], $original[$id]->getOutEdges());
            self::assertSame($original[42], $edge->getDestNode());
            self::assertNull($edge->getValue());
            self::assertFalse($edge->isLazy());
            self::assertFalse($edge->isWeak());
            self::assertFalse($edge->isReferencedByConstructor());
            self::assertFalse($edge->isFromMultiUseArgument());
            self::assertFalse($edge->isFromExpression());
        }
        self::assertSame($reference, $in[4]->getValue());
        self::assertTrue($in[4]->isLazy());

        $builder->setAlias('-3', '042');
        $builder->register('missing');
        $pass->process($builder);
        self::assertFalse($graph->hasNode('42'));
        self::assertCount(6, $graph->getNode('042')->getInEdges());
        self::assertCount(2, $graph->getNode('missing')->getInEdges());
        self::assertSame([], $original[42]->getInEdges());
        self::assertSame($original[42], $in[0]->getDestNode());
    }

    public function testPackedNumericKeysWithHolesAndForwardLinks()
    {
        $builder = new ContainerBuilder();
        $builder->register('end');
        for ($i = 0; $i < 128; ++$i) {
            $builder->setAlias((string) $i, $i < 126 ? (string) ($i + 2) : 'end');
        }
        $builder->removeAlias('1');
        (new AnalyzeServiceReferencesPass(true, false))->process($builder);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $in = $graph->getNode('end')->getInEdges();
        self::assertCount(127, $in);
        self::assertSame('0', $in[0]->getSourceNode()->getId());
        self::assertSame('2', $in[1]->getSourceNode()->getId());
        self::assertSame('127', $in[126]->getSourceNode()->getId());
    }

    public function testCustomBuilderSeesOneLookupPerResolvedAlias()
    {
        $builder = new class extends ContainerBuilder {
            public array $lookups = [];

            public function getDefinition(string $id): Definition
            {
                $this->lookups[] = [$id, count($this->getCompiler()->getServiceReferenceGraph()->getNodes())];

                return parent::getDefinition($id);
            }
        };
        $builder->register('end');
        $builder->setAlias('start', 'middle');
        $builder->setAlias('ignored', 'absent');
        $builder->setAlias('middle', 'end');
        (new AnalyzeServiceReferencesPass())->process($builder);
        self::assertSame([['end', 0], ['end', 2]], $builder->lookups);
    }

    public function testLateCastChangesTheLiveTargetOnlyOnce()
    {
        $builder = new ContainerBuilder();
        $original = $builder->register('end');
        $builder->setAlias('first', 'end');
        $last = new class('end') extends Alias {
            public ?ContainerBuilder $builder = null;
            public array $prefixes = [];

            public function __toString(): string
            {
                if ($this->builder) {
                    $this->prefixes[] = array_keys($this->builder->getCompiler()->getServiceReferenceGraph()->getNodes());
                    $this->builder->register('end');
                }

                return parent::__toString();
            }
        };
        $builder->setAlias('last', $last);
        $last->builder = $builder;
        (new AnalyzeServiceReferencesPass())->process($builder);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        self::assertSame([['first', 'end']], $last->prefixes);
        self::assertSame($original, $graph->getNode('first')->getOutEdges()[0]->getDestNode()->getValue());
        self::assertNotSame($original, $graph->getNode('end')->getValue());
        self::assertSame($builder->getDefinition('end'), $graph->getNode('end')->getValue());
    }

    public function testFailedCastKeepsThePrefixAndThePassCanBeReused()
    {
        $builder = new ContainerBuilder();
        $builder->register('target');
        $builder->setAlias('first', 'target');
        $bad = new class('target') extends Alias {
            public ?Throwable $failure = null;

            public function __toString(): string
            {
                if ($this->failure) {
                    throw $this->failure;
                }

                return parent::__toString();
            }
        };
        $builder->setAlias('bad', $bad);
        $builder->setAlias('after', 'target');
        $bad->failure = new LogicException('cast');
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $pass = new AnalyzeServiceReferencesPass();
        try {
            $pass->process($builder);
            self::fail('Missing exception from alias.');
        } catch (LogicException $e) {
            self::assertSame($bad->failure, $e);
        }
        self::assertSame(['first', 'target'], array_keys($graph->getNodes()));
        self::assertCount(1, $graph->getNode('target')->getInEdges());
        $builder->removeAlias('bad');
        $pass->process($builder);
        self::assertCount(2, $graph->getNode('target')->getInEdges());
    }

    public function testLazyAliasInitializesAtItsOwnPosition()
    {
        $builder = new ContainerBuilder();
        $builder->register('end');
        $builder->setAlias('first', 'end');
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $prefix = [];
        $lazy = (new ReflectionClass(Alias::class))->newLazyGhost(static function (Alias $alias) use (&$prefix, $graph) {
            $prefix[] = array_keys($graph->getNodes());
            $alias->__construct('end');
        });
        (new ReflectionProperty($builder, 'aliasDefinitions'))->setValue($builder, $builder->getAliases() + ['lazy' => $lazy]);
        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $pass->process($builder);
        self::assertSame([['first', 'end']], $prefix);
        self::assertSame($lazy, $graph->getNode('lazy')->getValue());
    }
}
