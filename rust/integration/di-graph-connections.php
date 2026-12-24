<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphEdge;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_connect_references as connectReferences;
use function symfony_rust_reference_analysis as referenceAnalysis;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== function_exists('symfony_rust_connect_references')) {
    throw new LogicException('Unexpected connection backend.');
}

$builder = new ContainerBuilder();
$root = $builder->register('0');
$target = $builder->register('01');
$ref = new Reference('01', 4);
$root->addArgument(new IteratorArgument([$ref, $ref]))->addArgument(new Reference('0'));
$pass = new AnalyzeServiceReferencesPass();
$graph = $builder->getCompiler()->getServiceReferenceGraph();

foreach (['graph' => $graph, 'definitions' => $builder->getDefinitions(), 'aliases' => [], 'currentId' => '0'] as $field => $value) {
    (new ReflectionProperty($pass, $field))->setValue($pass, $value);
}
if ($native && !class_exists(ServiceReferenceGraphEdge::class, false)) {
    if (connectReferences($pass, $builder, $root) || $graph->getNodes() || class_exists(ServiceReferenceGraphEdge::class, false)) {
        throw new LogicException('The native writer must leave autoload to the original traversal.');
    }
}

class_exists(ServiceReferenceGraphNode::class);
class_exists(ServiceReferenceGraphEdge::class);
for ($i = 0; $i < 128; ++$i) {
    if ($native) {
        $graph->clear();
        if (3 !== count(referenceAnalysis($pass, $builder, $root)) || $graph->getNodes()) {
            throw new LogicException('Reading the plan changed the graph.');
        }
        if (!connectReferences($pass, $builder, $root)) {
            throw new LogicException('Expected native graph construction.');
        }
    } else {
        $pass->process($builder);
    }
    $from = $graph->getNode('0');
    $to = $graph->getNode('01');
    $out = $from->getOutEdges();
    $in = $to->getInEdges();
    if (3 !== count($out) || [$out[0], $out[1]] !== $in || $out[0] === $out[1]
        || [$out[2]] !== $from->getInEdges() || $in[1]->getSourceNode() !== $from || $in[1]->getDestNode() !== $to
        || $in[1]->getValue() !== $ref || !$in[1]->isWeak() || !$in[1]->isLazy()
        || !$in[1]->isFromMultiUseArgument() || !$in[1]->isReferencedByConstructor() || $in[1]->isFromExpression()
    ) {
        throw new LogicException('Incorrect shared graph state.');
    }
}

if (!$native) {
    return;
}

$snapshot = $graph->getNodes();
if (!connectReferences($pass, $builder, $root) || 6 !== count($from->getOutEdges()) || 4 !== count($to->getInEdges())
    || 3 !== count($out) || 2 !== count($in) || $snapshot !== $graph->getNodes()
) {
    throw new LogicException('Appending to existing nodes changed prior snapshots.');
}
$graph->clear();
$graph->connect('previous', null, '01', new Definition());
$before = $graph->getNodes();
if (connectReferences($pass, $builder, $root) || $graph->getNodes() !== $before || 1 !== count($before['01']->getInEdges())) {
    throw new LogicException('The writer partially applied a conflicting root.');
}
$graph->clear();
$builder->register('01');
if (connectReferences($pass, $builder, $root) || connectReferences(null, $builder, $root) || $graph->getNodes()) {
    throw new LogicException('Unexpected write from a detached snapshot.');
}
