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

/**
 * Checks your services for circular references.
 *
 * References from method calls are ignored since we might be able to resolve
 * these references depending on the order in which services are called.
 *
 * Circular reference from method calls will only be detected at run-time.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class CheckCircularReferencesPass implements CompilerPassInterface
{
    private array $currentPath;
    private array $checkedNodes;
    private array $checkedLazyNodes;

    /**
     * Checks the ContainerBuilder object for circular references.
     */
    public function process(ContainerBuilder $container): void
    {
        $graph = $container->getCompiler()->getServiceReferenceGraph();

        $this->checkedNodes = [];
        if (!$nodes = $graph->getNodes()) {
            return;
        }

        static $enabled, $bound = 0;
        if (($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_reference_cycles'))
            && null !== $visit = referenceCycles($nodes, $this->checkedLazyNodes ?? null, $bound)
        ) {
            [$this->checkedNodes, $this->currentPath, $lazy, $bound, $start] = $visit;
            if (null !== $lazy) {
                $this->checkedLazyNodes = $lazy;
            }
            if (null !== $start) {
                throw new ServiceCircularReferenceException($this->currentPath[$start], \array_slice($this->currentPath, $start));
            }

            return;
        }

        foreach ($nodes as $node) {
            $this->currentPath = [$node->getId()];

            $this->checkOutEdges($node->getOutEdges(), $bound);
        }
    }

    /**
     * Checks for circular references.
     *
     * @param ServiceReferenceGraphEdge[] $edges An array of Edges
     *
     * @throws ServiceCircularReferenceException when a circular reference is found
     */
    private function checkOutEdges(array $edges, int $bound): void
    {
        foreach ($edges as $edge) {
            $node = $edge->getDestNode();
            $id = $node->getId();

            if (!empty($this->checkedNodes[$id])) {
                continue;
            }

            $isLeaf = (bool) $node->getValue();
            $isConcrete = !$edge->isLazy() && !$edge->isWeak();

            // Skip already checked lazy services if they are still lazy. Will not gain any new information.
            if (!empty($this->checkedLazyNodes[$id]) && (!$isLeaf || !$isConcrete)) {
                continue;
            }

            // Process concrete references, otherwise defer check circular references for lazy edges.
            if (!$isLeaf || $isConcrete) {
                // Keep the original function binding if a later graph requires PHP.
                $searchKey = $bound & 1 ? searchPath($id, $this->currentPath, true) : array_search($id, $this->currentPath, true);
                $this->currentPath[] = $id;

                if (false !== $searchKey) {
                    throw new ServiceCircularReferenceException($id, \array_slice($this->currentPath, $searchKey));
                }

                $this->checkOutEdges($node->getOutEdges(), $bound);

                $this->checkedNodes[$id] = true;
                unset($this->checkedLazyNodes[$id]);
            } else {
                $this->checkedLazyNodes[$id] = true;
            }

            if ($bound & 2) {
                popPath($this->currentPath);
            } else {
                array_pop($this->currentPath);
            }
        }
    }
}
