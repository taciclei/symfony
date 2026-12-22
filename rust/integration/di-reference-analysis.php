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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_reference_analysis as referenceAnalysis;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || $native !== function_exists('symfony_rust_reference_analysis')) {
    throw new LogicException('Unexpected analysis backend.');
}

$builder = new ContainerBuilder();
$target = $builder->register('target');
$other = $builder->register('other');
$ref = new Reference('target');
$root = $builder->register('root')->setArguments([new IteratorArgument([$ref]), new Reference('other')]);
$pass = new AnalyzeServiceReferencesPass();
$graph = $builder->getCompiler()->getServiceReferenceGraph();
if ('early' === $argv[2]) {
    class_exists(ServiceReferenceGraphEdge::class);
}
if ('late' === $argv[2]) {
    spl_autoload_register(static function (string $class) use ($builder, &$other): void {
        if (ServiceReferenceGraphEdge::class === $class) {
            $other = $builder->register('other');
        }
    }, true, true);
}
for ($i = 0; $i < 128; ++$i) {
    $pass->process($builder);
    $edges = $graph->getNode('root')->getOutEdges();
    if (2 !== count($edges) || !$edges[0]->isLazy() || !$edges[0]->isFromMultiUseArgument() || $edges[0]->getValue() !== $ref
        || $edges[1]->isLazy() || $edges[1]->getDestNode()->getValue() !== $other
    ) {
        throw new LogicException('Unexpected service edges.');
    }
}

if (!$native) {
    return;
}

(new ReflectionProperty($pass, 'definitions'))->setValue($pass, $builder->getDefinitions());
(new ReflectionProperty($pass, 'aliases'))->setValue($pass, $builder->getAliases());
$rows = referenceAnalysis($pass, $builder, $root);
if (['target', $target, $ref, true, false, true, true] !== ($rows[0] ?? null) || 2 !== count($rows)) {
    throw new LogicException('Unexpected native edge layout.');
}
$custom = new class('target') extends Reference {
    public function __toString(): string
    {
        throw new LogicException('Unexpected user callback.');
    }
};
$deep = $ref;
for ($i = 0; $i < 64; ++$i) {
    $deep = [$deep];
}
foreach ([$custom, $deep, new stdClass(), unserialize(serialize($ref))] as $value) {
    if (null !== referenceAnalysis($pass, $builder, new Definition(null, [$ref, $value]))) {
        throw new LogicException('Expected the entire root to be delegated.');
    }
}
$builder->register('other');
if (null !== referenceAnalysis($pass, $builder, $root) || null !== referenceAnalysis(null, $builder, $root)) {
    throw new LogicException('Unexpected detached definition snapshot.');
}
