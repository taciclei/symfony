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

use function symfony_rust_alias_removal as aliasRemoval;

/**
 * Remove private aliases from the container. They were only used to establish
 * dependencies between services, and these dependencies have been resolved in
 * one of the previous passes.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class RemovePrivateAliasesPass implements CompilerPassInterface
{
    /**
     * Removes private aliases from the ContainerBuilder.
     */
    public function process(ContainerBuilder $container): void
    {
        $aliases = $container->getAliases();
        static $enabled;
        if (($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_alias_removal'))
            && ContainerBuilder::class === $container::class
            && null !== $step = aliasRemoval($container, $aliases, 0)
        ) {
            while (true !== $step) {
                [$next, $id, $message] = $step;
                if (\is_string($message)) {
                    // Plain messages need no environment substitution.
                    $container->removeAlias($id);
                    $container->getCompiler()->log($this, $message);
                } elseif (null === $message || !$aliases[$id]->isPublic()) {
                    $container->removeAlias($id);
                    $container->log($this, \sprintf('Removed service "%s"; reason: private alias.', $id));
                }
                if (!$next) {
                    return;
                }
                $step = aliasRemoval($container, $aliases, $next);
            }

            return;
        }

        foreach ($aliases as $id => $alias) {
            if ($alias->isPublic()) {
                continue;
            }

            $container->removeAlias($id);
            $container->log($this, \sprintf('Removed service "%s"; reason: private alias.', $id));
        }
    }
}
