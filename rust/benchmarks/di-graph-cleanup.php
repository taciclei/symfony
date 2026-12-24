<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraph;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([AnalyzeServiceReferencesPass::class, ContainerBuilder::class, ServiceReferenceGraph::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_clear_graph')) {
    throw new LogicException('Missing native graph cleanup.');
}

$results = [];
foreach ([1, 4, 64, 256] as $size) {
    foreach (['aliases', 'direct', 'dense', 'self', 'snapshot', 'retained'] as $kind) {
        $builder = new ContainerBuilder();
        $builder->register('target');
        for ($i = 0; $i < $size; ++$i) {
            $id = 'user.'.$i;
            if ('aliases' === $kind) {
                $builder->setAlias($id, 'target');
            } else {
                $ref = new Reference('self' === $kind ? $id : 'target');
                $builder->register($id)->setArguments(array_fill(0, 'dense' === $kind ? 6 : 1, $ref));
            }
        }

        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $edges = $graph->getNode('user.0')->getOutEdges();
        if (count($edges) !== ('dense' === $kind ? 6 : 1)) {
            throw new LogicException('Incorrect graph before cleanup.');
        }
        unset($edges);
        $graph->clear();

        $count = max(16, intdiv($iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            $pass->process($builder);
            if ('snapshot' === $kind) {
                $nodes = $graph->getNodes();
            } elseif ('retained' === $kind) {
                $incoming = $graph->getNode('target')->getInEdges();
            }

            $start = hrtime(true);
            $graph->clear();
            $elapsed += hrtime(true) - $start;

            if ($graph->getNodes()
                || (isset($nodes) && ($nodes['target']->getInEdges() || $nodes['user.0']->getOutEdges()))
                || (isset($incoming) && (count($incoming) !== $size || $incoming[0]->getSourceNode()->getOutEdges()))
            ) {
                throw new LogicException('Cleanup changed a retained snapshot or left a live edge.');
            }
            unset($nodes, $incoming);
        }
        $results['cleanup '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
