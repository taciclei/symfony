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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\VarExporter\DeepCloner;

use function array_key_last as lastKey;
use function symfony_rust_decorator_bindings as stackBindings;
use function symfony_rust_decorator_stack as expandStack;
use function symfony_rust_decorator_stacks as collectStacks;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 */
class ResolveDecoratorStackPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        static $native;
        $native ??= \extension_loaded('symfony_rust')
            && \function_exists('symfony_rust_decorator_stacks')
            && \function_exists('symfony_rust_decorator_stack')
            && \function_exists('symfony_rust_decorator_bindings');
        $definitions = $container->getDefinitions();
        $stacks = $native ? collectStacks($definitions) : null;
        if (null !== $stacks) {
            $definitions = [];
        } else {
            $stacks = [];
        }

        // Custom definitions and tag decorators can change later services.
        foreach ($definitions as $id => $definition) {
            if (!$definition->hasTag('container.stack')) {
                continue;
            }

            if (!$definition instanceof ChildDefinition) {
                throw new InvalidArgumentException(\sprintf('Invalid service "%s": only definitions with a "parent" can have the "container.stack" tag.', $id));
            }

            if (!$stack = $definition->getArguments()) {
                throw new InvalidArgumentException(\sprintf('Invalid service "%s": the stack of decorators is empty.', $id));
            }

            $stacks[$id] = $stack;
            $definitionCloner = null;
            $stackCloner = null;
            $hasTagDecorator = false;

            foreach ($definition->getTag('container.tag_decorator') as $tag) {
                if (!$decoratesTag = $tag['decorates_tag'] ?? null) {
                    continue;
                }

                if ($definition->getDecoratedService()) {
                    throw new InvalidArgumentException(\sprintf('Service stack "%s" cannot have both "decorates" and "decorates_tag".', $id));
                }

                $priority = $tag['priority'] ?? 0;
                $invalidBehavior = $tag['on_invalid'] ?? ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE;

                if (!$taggedServices = $container->findTaggedServiceIds($decoratesTag)) {
                    if (ContainerInterface::IGNORE_ON_INVALID_REFERENCE === $invalidBehavior) {
                        continue;
                    }

                    if (ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE === $invalidBehavior) {
                        throw new ServiceNotFoundException($decoratesTag, $id);
                    }
                }
                $definitionCloner ??= new DeepCloner($definition);
                $stackCloner ??= new DeepCloner($stack);
                $hasTagDecorator = true;

                foreach ($taggedServices as $taggedServiceId => $_) {
                    $cloneId = '.stack.'.$taggedServiceId.'.'.$id;
                    $container->setDefinition($cloneId, $definitionCloner->clone())
                        ->clearTag('container.tag_decorator')->clearTag('container.excluded')
                        ->setDecoratedService($taggedServiceId, null, $priority, $invalidBehavior)
                        ->addTag('container.decoration_order', ['alias' => $id]);
                    $stacks[$cloneId] = $stackCloner->clone();
                }
            }

            if ($hasTagDecorator) {
                $container->removeDefinition($id);
                unset($stacks[$id]);
            }
        }

        unset($definitions);

        if (!$stacks) {
            return;
        }

        $resolvedDefinitions = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            if (!isset($stacks[$id])) {
                $resolvedDefinitions[$id] = $definition;
                continue;
            }

            $resolved = $this->resolveStack($stacks, [(string) $id], $native);

            if ($decoratedService = $definition->getDecoratedService()) {
                // Propagate decoration and its order constraints to the innermost definition in the stack,
                // so that DecoratorServicePass can wire it to the original service.
                end($resolved);
                $resolved[key($resolved)]->setDecoratedService($decoratedService[0], $decoratedService[1], $decoratedService[2], $decoratedService[3] ?? ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE);

                foreach ($definition->getTag('container.decoration_order') as $constraints) {
                    $resolved[key($resolved)]->addTag('container.decoration_order', $constraints);
                }
                $resolved[key($resolved)]->addTag('container.decoration_order', ['alias' => $id]);
            }

            foreach (array_reverse($resolved, true) as $k => $v) {
                $resolvedDefinitions[$k] = $v;
            }

            $alias = $container->setAlias($id, $k);

            if ($definition->getChanges()['public'] ?? false) {
                $alias->setPublic($definition->isPublic());
            }

            if ($definition->isDeprecated()) {
                $alias->setDeprecated(...array_values($definition->getDeprecation('%alias_id%')));
            }
        }

        $container->setDefinitions($resolvedDefinitions);
    }

    private function resolveStack(array $stacks, array $path, bool $native = false): array
    {
        // Bind the original namespace calls before skipping their PHP path.
        static $searchReady, $popReady;
        if ($native && $searchReady && null !== $definitions = expandStack($stacks, $path[0], $popReady ?? false)) {
            // Expanded IDs always begin with a dot. A list reports the cycle.
            if (isset($definitions[0])) {
                throw new ServiceCircularReferenceException($definitions[0], $definitions);
            }
            $decoratedId = lastKey($definitions);
        } else {
            $id = end($path);
            $prefix = '.'.$id.'.';

            if (!isset($stacks[$id])) {
                return [$id => new ChildDefinition($id)];
            }

            if (key($path) !== $searchKey = array_search($id, $path, true)) {
                throw new ServiceCircularReferenceException($id, \array_slice($path, $searchKey));
            }
            $searchReady ??= $native && stackBindings(false);
            $definitions = [];
            foreach ($stacks[$id] as $k => $definition) {
                if ($definition instanceof ChildDefinition && isset($stacks[$definition->getParent()])) {
                    $path[] = $definition->getParent();
                    $definition = DeepCloner::deepClone($definition);
                } elseif ($definition instanceof Definition) {
                    $definitions[$decoratedId = $prefix.$k] = $definition;
                    continue;
                } elseif ($definition instanceof Reference || $definition instanceof Alias) {
                    $path[] = (string) $definition;
                } else {
                    throw new InvalidArgumentException(\sprintf('Invalid service "%s": unexpected value of type "%s" found in the stack of decorators.', $id, get_debug_type($definition)));
                }

                $p = $prefix.$k;

                foreach ($this->resolveStack($stacks, $path) as $k => $v) {
                    $definitions[$decoratedId = $p.$k] = $definition instanceof ChildDefinition ? $definition->setParent($k) : new ChildDefinition($k);
                    $definition = null;
                }
                array_pop($path);
                $popReady ??= $searchReady && stackBindings(true);
            }
        }

        if (1 === \count($path)) {
            foreach ($definitions as $k => $definition) {
                if (\is_string($definition)) {
                    $definitions[$k] = $definition = new ChildDefinition($definition);
                }
                $definition->setPublic(false)->setTags([])->setDecoratedService($decoratedId);
            }
            $definition->setDecoratedService(null);
        }

        return $definitions;
    }
}
