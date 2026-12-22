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

use function symfony_rust_abstract_removal as abstractRemoval;
use function symfony_rust_plain_abstract as plainAbstract;

/**
 * Removes abstract Definitions.
 */
class RemoveAbstractDefinitionsPass implements CompilerPassInterface
{
    /**
     * Removes abstract definitions from the ContainerBuilder.
     */
    public function process(ContainerBuilder $container): void
    {
        $definitions = $container->getDefinitions();
        static $enabled;
        if (($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_abstract_removal') && \function_exists('symfony_rust_plain_abstract'))
            && ContainerBuilder::class === $container::class
            && null !== $step = abstractRemoval($definitions, 0)
        ) {
            // Keep the original keys but read the next flag only after logging.
            while (true !== $step) {
                [$next, $id] = $step;
                $definition = $definitions[$id];
                if (!isset($step[2]) || $definition->isAbstract()) {
                    if (isset($step[2]) || !plainAbstract($container, (array) $definition)) {
                        $container->resolveEnvPlaceholders($definition);
                    }
                    $container->removeDefinition($id);
                    $container->log($this, \sprintf('Removed service "%s"; reason: abstract.', $id));
                }
                if (!$next) {
                    return;
                }
                $step = abstractRemoval($definitions, $next);
            }

            return;
        }

        foreach ($definitions as $id => $definition) {
            if ($definition->isAbstract()) {
                $container->resolveEnvPlaceholders($definition);
                $container->removeDefinition($id);
                $container->log($this, \sprintf('Removed service "%s"; reason: abstract.', $id));
            }
        }
    }
}
