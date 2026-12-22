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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_connected_definitions as connectedDefinitions;
use function symfony_rust_definition_references as definitionReferences;

/**
 * Removes unused service definitions from the container.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 * @author Nicolas Grekas <p@tchwork.com>
 */
class RemoveUnusedDefinitionsPass extends AbstractRecursivePass
{
    protected bool $skipScalars = true;

    private array $connectedIds = [];

    /**
     * Processes the ContainerBuilder to remove unused definitions.
     */
    public function process(ContainerBuilder $container): void
    {
        try {
            $this->enableExpressionProcessing();
            $this->container = $container;
            $aliases = $container->getAliases();

            // Connected definitions are either all services or a set of IDs.
            // A custom traversal can observe the queue as it is populated.
            static $enabled;
            $connectedIds = null;
            if (($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_connected_definitions'))
                && self::class === static::class && !$this->connectedIds
            ) {
                $connectedIds = connectedDefinitions($container);
                if (true === $connectedIds) {
                    return;
                }
            }

            if (null === $connectedIds) {
                $connectedIds = [];
                foreach ($aliases as $id => $alias) {
                    if ($alias->isPublic()) {
                        $this->connectedIds[] = (string) $aliases[$id];
                    }
                }

                foreach ($container->getDefinitions() as $id => $definition) {
                    if ($definition->isPublic()) {
                        $connectedIds[$id] = true;
                        $this->processValue($definition);
                    }
                }

                while ($this->connectedIds) {
                    $ids = $this->connectedIds;
                    $this->connectedIds = [];
                    foreach ($ids as $id) {
                        if (!isset($connectedIds[$id]) && $container->hasDefinition($id)) {
                            $connectedIds[$id] = true;
                            $this->processValue($container->getDefinition($id));
                        }
                    }
                }
            }

            foreach ($container->getDefinitions() as $id => $definition) {
                if (!isset($connectedIds[$id])) {
                    $container->removeDefinition($id);
                    $container->resolveEnvPlaceholders(!$definition->hasErrors() ? serialize($definition) : $definition);
                    $container->log($this, \sprintf('Removed service "%s"; reason: unused.', $id));
                }
            }
        } finally {
            $this->container = null;
            $this->connectedIds = [];
        }
    }

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        if (!$value instanceof Reference) {
            // A mixed graph can still contain ordinary definitions. Append
            // their references in order, including duplicates and missing IDs.
            static $enabled;
            if ($value instanceof Definition && self::class === static::class
                && ($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_definition_references'))
                && null !== $ids = definitionReferences($value)
            ) {
                foreach ($ids as $id) {
                    $this->connectedIds[] = $id;
                }

                return $value;
            }

            return parent::processValue($value, $isRoot);
        }

        if (ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE !== $value->getInvalidBehavior()) {
            $this->connectedIds[] = (string) $value;
        }

        return $value;
    }
}
