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

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_decorator_attributes as decoratorAttributes;
use function symfony_rust_decorator_candidate as decoratorCandidate;
use function symfony_rust_decorator_constraints as decoratorConstraints;

/**
 * Reads #[AsDecorator] and #[AsTagDecorator] attributes on definitions that are autowired
 * and don't have the "container.ignore_attributes" tag.
 */
final class AutowireAsDecoratorPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        static $native;
        $native ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_decorator_candidate') && \function_exists('symfony_rust_decorator_attributes');

        $previousClass = null;
        foreach ($container->getDefinitions() as $id => $definition) {
            // An attribute constructor can change the next definition.
            $accepted = $native ? decoratorCandidate($definition) : null;
            if (!($accepted ?? $this->accept($definition)) || !$reflectionClass = $container->getReflectionClass($definition->getClass(), false)) {
                continue;
            }

            // Only direct attributes have stable filters. Each service still
            // gets fresh instances and participates in resource tracking.
            $class = $native && \ReflectionClass::class === $reflectionClass::class ? $reflectionClass->getName() : null;
            if (null === $class || $previousClass !== $class) {
                $group = null !== $class ? decoratorAttributes($class) : null;
                if (null === $group) {
                    $decoratorAttributes = $reflectionClass->getAttributes(AsDecorator::class, \ReflectionAttribute::IS_INSTANCEOF);
                    $tagDecoratorAttributes = $reflectionClass->getAttributes(AsTagDecorator::class, \ReflectionAttribute::IS_INSTANCEOF);
                } elseif ($group >= 3) {
                    // A mixed list encodes the position of the single tag.
                    $decoratorAttributes = $reflectionClass->getAttributes();
                    $tagDecoratorAttributes = [$decoratorAttributes[$group - 3]];
                    unset($decoratorAttributes[$group - 3]);
                } else {
                    $decoratorAttributes = 1 === $group ? $reflectionClass->getAttributes() : [];
                    $tagDecoratorAttributes = 2 === $group ? $reflectionClass->getAttributes() : [];
                }
                $previousClass = null === $group ? null : $class;
            }

            if ($decoratorAttributes || $tagDecoratorAttributes) {
                $this->processClass($id, $container, $definition, $decoratorAttributes, $tagDecoratorAttributes);
            }
            if (null === $previousClass) {
                unset($decoratorAttributes, $tagDecoratorAttributes);
            }
        }
    }

    private function accept(Definition $definition): bool
    {
        return !$definition->hasTag('container.ignore_attributes') && $definition->isAutowired();
    }

    private function processClass(string $id, ContainerBuilder $container, Definition $definition, array $decoratorAttributes, array $tagDecoratorAttributes): void
    {
        if (1 === \count($decoratorAttributes) && !$tagDecoratorAttributes) {
            $attribute = $decoratorAttributes[0]->newInstance();
            $definition->setDecoratedService($attribute->decorates, null, $attribute->priority ?? 0, $attribute->onInvalid);
            self::setOrderConstraints($definition, $attribute);

            return;
        }

        foreach ($decoratorAttributes as $attribute) {
            $attribute = $attribute->newInstance();

            $clonedDefinition = clone $definition;
            $clonedDefinition->setDecoratedService($attribute->decorates, null, $attribute->priority ?? 0, $attribute->onInvalid);
            self::setOrderConstraints($clonedDefinition, $attribute, $id);
            $container->setDefinition(\sprintf('.decorator.%s.%s', $attribute->decorates, $id), $clonedDefinition);
        }

        foreach ($tagDecoratorAttributes as $attribute) {
            $attribute = $attribute->newInstance();

            $clonedDefinition = clone $definition;
            $tagAttributes = [
                'decorates_tag' => $attribute->tag,
                'priority' => $attribute->priority ?? 0,
            ];

            if (ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE !== $attribute->onInvalid) {
                $tagAttributes['on_invalid'] = $attribute->onInvalid;
            }

            $clonedDefinition->addResourceTag('container.tag_decorator', $tagAttributes);
            self::setOrderConstraints($clonedDefinition, $attribute, $id);
            $container->setDefinition(\sprintf('.tag_decorator.%s.%s', $attribute->tag, $id), $clonedDefinition);
        }

        $container->removeDefinition($id);
    }

    private static function setOrderConstraints(Definition $definition, AsDecorator|AsTagDecorator $attribute, ?string $alias = null): void
    {
        // Let PHP bind the namespace function on its first invocation.
        static $enabled;
        $constraints = $enabled ? decoratorConstraints($attribute) : null;
        if (null === $constraints) {
            $constraints = array_filter(['within' => (array) $attribute->within, 'around' => (array) $attribute->around]);
            $enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_decorator_constraints');
        }

        if ($constraints) {
            $definition->clearTag('container.decoration_order');

            if (null === $attribute->priority) {
                $constraints['priority'] = null;
            }
        }

        // decorators generated from this definition can be targeted by its id
        if (null !== $alias) {
            $constraints['alias'] = $alias;
        }

        if ($constraints) {
            $definition->addTag('container.decoration_order', $constraints);
        }
    }
}
