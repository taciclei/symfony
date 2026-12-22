<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;

use function array_pop as popPath;
use function array_search as searchPath;
use function symfony_rust_reference_cycles as referenceCycles;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_reference_cycles')) {
    throw new \LogicException('Unexpected reference graph backend.');
}

function installGraphFunctions(): void
{
    function array_search(mixed $needle, array $haystack, bool $strict = false): int|string|false
    {
        $GLOBALS['calls'][] = 'search';

        return searchPath($needle, $haystack, $strict);
    }

    function array_pop(array &$values): mixed
    {
        $GLOBALS['calls'][] = 'pop';

        return popPath($values);
    }
}

$phase = $argv[2] ?? 'plain';
$container = new ContainerBuilder();
$graph = $container->getCompiler()->getServiceReferenceGraph();
$pass = new CheckCircularReferencesPass();
$graph->connect('root', true, 'target', true);
$GLOBALS['calls'] = [];
if ('early' === $phase) {
    installGraphFunctions();
}
if ($native && ('early' === $phase ? null : [['target' => true], ['target'], null, 3, null]) !== referenceCycles($graph->getNodes(), null, 0)) {
    throw new \LogicException('Unexpected first graph result.');
}
$pass->process($container);
if ('late' === $phase) {
    installGraphFunctions();
}

$graph->clear();
$graph->connect('1', true, '1', true);
if ($native && 'plain' === $phase && [[], ['1', '1'], null, 1, 0] !== referenceCycles($graph->getNodes(), null, 0)) {
    throw new \LogicException('Unexpected cycle path.');
}
try {
    $pass->process($container);
    throw new \LogicException('Missing self reference.');
} catch (ServiceCircularReferenceException $e) {
    if (['1', '1'] !== $e->getPath()) {
        throw new \LogicException('Unexpected self reference.');
    }
}

$graph->clear();
$graph->connect('root', true, 'tail', true, lazy: true);
$root = $graph->getNode('root');
$root->addOutEdge(new class($root, $graph->getNode('tail')) extends ServiceReferenceGraphEdge {});
if ($native && null !== referenceCycles($graph->getNodes(), null, 3)) {
    throw new \LogicException('Expected custom edge delegation.');
}
$pass->process($container);
if (('early' === $phase ? ['search', 'pop', 'search', 'pop', 'search', 'pop'] : []) !== $GLOBALS['calls']) {
    throw new \LogicException('Unexpected graph function calls.');
}

if ($native && 'plain' === $phase) {
    $graph->clear();
    $graph->connect('a', true, 'b', true, weak: true);
    $nodes = $graph->getNodes();
    if ([[], ['b'], ['b' => true], 2, null] !== referenceCycles($nodes, null, 0)
        || null !== referenceCycles($nodes, ['bad' => false], 0)
        || null !== referenceCycles([], null, 0)
        || null !== referenceCycles([$root], null, 0)
        || null !== referenceCycles($nodes, null, -1)
        || null !== referenceCycles($nodes, null, 4)
    ) {
        throw new \LogicException('Unexpected graph inputs.');
    }
}
