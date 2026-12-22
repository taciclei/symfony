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

use function symfony_rust_extension_passes as extensionPasses;

/**
 * A pass to automatically process extensions if they implement
 * CompilerPassInterface.
 *
 * @author Wouter J <wouter@wouterj.nl>
 */
class ExtensionCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        static $native;
        if (($native ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_extension_passes'))
            && null !== $plan = extensionPasses($container)
        ) {
            if ($plan) {
                // Keep the pass snapshot alive through callbacks, including
                // those that remove passes or replace registered extensions.
                $index = 0;
                foreach ($container->getExtensions() as $extension) {
                    if ($plan[1][$index++] && $extension instanceof CompilerPassInterface) {
                        $extension->process($container);
                    }
                }
            }

            return;
        }

        $passes = $container->getCompilerPassConfig()->getPasses();

        foreach ($container->getExtensions() as $extension) {
            if (!$extension instanceof CompilerPassInterface || \in_array($extension, $passes, true)) {
                continue;
            }

            $extension->process($container);
        }
    }
}
