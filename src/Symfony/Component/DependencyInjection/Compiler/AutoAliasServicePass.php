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

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

use function symfony_rust_auto_alias as autoAlias;

/**
 * Sets a service to be an alias of another one, given a format pattern.
 */
class AutoAliasServicePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds('auto_alias') as $serviceId => $tags) {
            static $native;
            $native ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_auto_alias');

            foreach ($tags as $tag) {
                if (!isset($tag['format'])) {
                    throw new InvalidArgumentException(\sprintf('Missing tag information "format" on auto_alias service "%s".', $serviceId));
                }

                // Each successful alias removes its definition. Always resolve
                // the next tag against the live container.
                $target = $native && \is_array($tag) ? autoAlias($container, $tag['format']) : null;
                $aliasId = $target ?? $container->getParameterBag()->resolveValue($tag['format']);
                if (false === $target || (null === $target && !$container->hasDefinition($aliasId) && !$container->hasAlias($aliasId))) {
                    continue;
                }

                $alias = new Alias($aliasId, $container->getDefinition($serviceId)->isPublic());
                $container->setAlias($serviceId, $alias);
            }
        }
    }
}
