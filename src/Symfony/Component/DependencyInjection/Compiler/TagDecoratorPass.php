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
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\VarExporter\DeepCloner;

use function symfony_rust_tag_decorator_mode as tagDecoratorMode;
use function symfony_rust_tag_decorator_reusable as tagDecoratorReusable;

/**
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 */
final class TagDecoratorPass implements CompilerPassInterface
{
    private const MISSING = -1;
    private const SKIP = 0;
    private const MULTIPLE = 2;

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedResourceIds('container.tag_decorator', false) as $id => $tags) {
            static $native;
            $native ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_tag_decorator_mode') && \function_exists('symfony_rust_tag_decorator_reusable');

            $definition = $container->getDefinition($id);
            $definitionCloner = $prototype = null;

            foreach ($tags as $tag) {
                if (!$decoratesTag = $tag['decorates_tag'] ?? null) {
                    continue;
                }

                $priority = $tag['priority'] ?? 0;
                $invalidBehavior = $tag['on_invalid'] ?? ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE;
                $taggedServices = $container->findTaggedServiceIds($decoratesTag);

                $mode = $native ? tagDecoratorMode($taggedServices, $invalidBehavior) : null;
                if (null === $mode && !$taggedServices) {
                    $mode = match ($invalidBehavior) {
                        ContainerInterface::IGNORE_ON_INVALID_REFERENCE => self::SKIP,
                        ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE => self::MISSING,
                        default => null,
                    };
                }
                if (self::SKIP === $mode) {
                    continue;
                }
                if (self::MISSING === $mode) {
                    throw new ServiceNotFoundException($decoratesTag, $id);
                }

                $definitionCloner ??= new DeepCloner($definition);
                // Preserve the serialized snapshot, including omitted defaults.
                // Only plain definitions without nested identities can share it.
                if (self::MULTIPLE === $mode && null === $prototype && tagDecoratorReusable($definitionCloner->toArray())) {
                    $prototype = $definitionCloner->clone();
                }

                $order = ['alias' => $id];
                foreach ($taggedServices as $taggedServiceId => $_) {
                    $container->setDefinition('.decorator.'.$taggedServiceId.'.'.$id, $prototype ? clone $prototype : $definitionCloner->clone())
                        ->clearTag('container.tag_decorator')->clearTag('container.excluded')
                        ->setDecoratedService($taggedServiceId, null, $priority, $invalidBehavior)
                        ->addTag('container.decoration_order', $order);
                }
            }

            $container->removeDefinition($id);
        }
    }
}
