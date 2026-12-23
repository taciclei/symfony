<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraph;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphNode;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_clear_graph as clearGraph;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== function_exists('symfony_rust_clear_graph')) {
    throw new LogicException('Unexpected cleanup backend.');
}

$graph = new ServiceReferenceGraph();
$loaded = class_exists(ServiceReferenceGraphNode::class, false);
if ($native && (null !== clearGraph(null) || null !== clearGraph($graph) || class_exists(ServiceReferenceGraphNode::class, false) !== $loaded)) {
    throw new LogicException('Empty cleanup must leave the autoloader alone.');
}

$definition = new Definition();
for ($i = 0; $i < 128; ++$i) {
    $size = [1, 4, 64, 65, 256][$i % 5];
    $target = $i % 2 ? '00' : '0';
    for ($j = 0; $j < $size; ++$j) {
        $graph->connect((string) $j, $definition, $target, $definition, new Reference($target));
    }
    $before = $graph->getNodes();
    $dest = $before[$target];
    $incoming = $dest->getInEdges();
    $last = $before[array_key_last($before)];
    if ($native) {
        if ($last !== clearGraph($graph) || $before !== $graph->getNodes()) {
            throw new LogicException('Expected native cleanup and the final iteration variable.');
        }
    } else {
        $graph->clear();
    }
    foreach ($before as $node) {
        if ($node->getInEdges() || $node->getOutEdges()) {
            throw new LogicException('Snapshot still contains live links.');
        }
    }
    if ($size !== count($incoming) || $incoming[0]->getDestNode() !== $dest || $incoming[0]->getSourceNode() !== $before[0]) {
        throw new LogicException('Retaining edge lists must preserve their contents.');
    }
    $graph->clear();
}

if (!$native) {
    return;
}

$graph->connect('a', $definition, 'b', $definition);
$original = $graph->getNodes();
$source = $original['a'];
$target = $original['b'];
$edge = $source->getOutEdges()[0];
$nodes = new ReflectionProperty($graph, 'nodes');
$lazy = (new ReflectionClass(ServiceReferenceGraphNode::class))->newLazyGhost(static function () {
    throw new LogicException('Unexpected lazy initialization.');
});
$custom = new class('c', null) extends ServiceReferenceGraphNode {};
foreach ([$custom, $lazy, new stdClass(), null] as $bad) {
    $nodes->setValue($graph, $original + ['late' => $bad]);
    if (null !== clearGraph($graph) || [$edge] !== $source->getOutEdges() || [$edge] !== $target->getInEdges()) {
        throw new LogicException('A late override must reject the complete batch.');
    }
}
$nodes->setValue($graph, $original + ['again' => $source]);
if ($source !== clearGraph($graph) || $source->getOutEdges() || $target->getInEdges()) {
    throw new LogicException('Duplicate entries changed the final node.');
}
$nodes->setValue($graph, []);
