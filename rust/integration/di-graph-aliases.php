<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphEdge;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function symfony_rust_connect_aliases as connectAliases;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== function_exists('symfony_rust_connect_aliases')) {
    throw new LogicException('Unexpected alias backend.');
}

$builder = new ContainerBuilder();
$builder->register('target');
$builder->setAlias('a', 'target');
$builder->setAlias('b', 'target');
for ($i = 0; $i < 8; ++$i) {
    $builder->setAlias('absent.'.$i, 'missing');
}
$pass = new AnalyzeServiceReferencesPass();
$graph = $builder->getCompiler()->getServiceReferenceGraph();
$snapshot = static function () use ($pass, $graph, $builder): void {
    foreach (['graph' => $graph, 'aliases' => $builder->getAliases(), 'definitions' => $builder->getDefinitions()] as $key => $value) {
        (new ReflectionProperty($pass, $key))->setValue($pass, $value);
    }
};

if (!class_exists(ServiceReferenceGraphEdge::class, false)) {
    $snapshot();
    $autoload = static function (string $name) use ($builder, &$replacement): void {
        if (ServiceReferenceGraphEdge::class === $name) {
            $replacement = $builder->register('target');
        }
    };
    spl_autoload_register($autoload, true, true);
    try {
        if ($native && (null !== connectAliases($pass, $builder, null) || $graph->getNodes() || isset($replacement))) {
            throw new LogicException('Alias planning must leave first autoload to PHP.');
        }
        $pass->process($builder);
        if (!isset($replacement) || $graph->getNode('target')->getValue() !== $replacement
            || $graph->getNode('a')->getOutEdges()[0]->getDestNode() === $graph->getNode('target')
        ) {
            throw new LogicException('The next lookup must observe autoload side effects.');
        }
    } finally {
        spl_autoload_unregister($autoload);
    }
}

class_exists(ServiceReferenceGraphNode::class);
class_exists(ServiceReferenceGraphEdge::class);
for ($i = 1; $i < 8; ++$i) {
    $builder->removeAlias('absent.'.$i);
}
$builder->removeAlias('a');
$builder->removeAlias('b');
$builder->register('01')->setLazy(true);
$first = $builder->setAlias('-1', '0');
$builder->setAlias('discard', '01');
$builder->setAlias('0', '00');
$builder->setAlias('00', '01');
$builder->setAlias('missing', 'unknown');
$builder->removeAlias('discard');
$snapshot();
for ($i = 0; $i < 128; ++$i) {
    if ($native) {
        $graph->clear();
        if (!connectAliases($pass, $builder, null)) {
            throw new LogicException('Expected native alias construction.');
        }
    } else {
        $pass->process($builder);
    }
    $nodes = $graph->getNodes();
    $in = $nodes['01']->getInEdges();
    if ([-1, '01', 0, '00'] !== array_keys($nodes) || $nodes[-1]->getValue() !== $first
        || '-1' !== $nodes[-1]->getId() || '0' !== $nodes[0]->getId()
        || 3 !== count($in) || $in[0] !== $nodes[-1]->getOutEdges()[0]
        || $in[1] !== $nodes[0]->getOutEdges()[0] || $in[2] !== $nodes['00']->getOutEdges()[0]
        || null !== $in[0]->getValue() || $in[0]->isLazy() || $in[0]->isWeak()
        || $in[0]->isReferencedByConstructor() || $in[0]->isFromMultiUseArgument() || $in[0]->isFromExpression()
    ) {
        throw new LogicException('Alias identity, order or flags changed.');
    }
}

if (!$native) {
    return;
}

if (connectAliases($pass, $builder, null) || $nodes !== $graph->getNodes() || $in !== $nodes['01']->getInEdges()) {
    throw new LogicException('The alias writer requires an empty graph.');
}
$graph->clear();
$original = $builder->getDefinition('01');
$graph->connect('-1', $first, '01', $original);
$edge = $graph->getNode('01')->getInEdges()[0];
if (connectAliases($pass, $builder, '0') || connectAliases($pass, $builder, 'absent.0')
    || connectAliases($pass, $builder, 'unknown') || connectAliases($pass, $builder, -1)
    || !connectAliases($pass, $builder, '-1')
    || [-1, '01', 0, '00'] !== array_keys($graph->getNodes())
    || 3 !== count($graph->getNode('01')->getInEdges()) || $edge !== $graph->getNode('01')->getInEdges()[0]
) {
    throw new LogicException('Resuming must preserve the original edge and skip missing aliases.');
}
$graph->clear();
$graph->connect('-1', $first, '01', clone $original);
if (connectAliases($pass, $builder, '-1') || 2 !== count($graph->getNodes())) {
    throw new LogicException('A replaced target must prevent resumption.');
}
$graph->clear();
$builder->setAlias('another', '01');
if (connectAliases($pass, $builder, null) || $graph->getNodes()) {
    throw new LogicException('The alias snapshot has detached.');
}
$snapshot();
$builder->register('01');
if (connectAliases($pass, $builder, null) || $graph->getNodes()) {
    throw new LogicException('The definition snapshot has detached.');
}
$builder->setAlias('custom', new class('01') extends Alias {});
$snapshot();
if (connectAliases($pass, $builder, null) || $graph->getNodes()) {
    throw new LogicException('A custom alias requires PHP before the first write.');
}
$builder->removeAlias('custom');
$table = new ReflectionProperty($builder, 'aliasDefinitions');
$reflection = new ReflectionClass(Alias::class);
$lazy = $reflection->newLazyGhost(static function () {
    throw new LogicException('Unexpected initialization.');
});
$good = $builder->getAliases();
foreach ([$lazy, $reflection->newInstanceWithoutConstructor(), new stdClass(), null] as $bad) {
    $aliases = $good + ['late' => $bad];
    $table->setValue($builder, $aliases);
    $snapshot();
    if (connectAliases($pass, $builder, null) || $graph->getNodes()) {
        throw new LogicException('Invalid alias was accepted.');
    }
}
if (!$reflection->isUninitializedLazyObject($lazy)) {
    throw new LogicException('Alias planning initialized a lazy object.');
}
$table->setValue($builder, $good);

$builder->setAlias('cycle.a', 'cycle.b');
$builder->setAlias('cycle.b', 'cycle.a');
$snapshot();
if (connectAliases($pass, $builder, null) || connectAliases(null, $builder, null) || connectAliases($pass, null, null) || $graph->getNodes()) {
    throw new LogicException('Invalid plans must be refused before the first write.');
}
