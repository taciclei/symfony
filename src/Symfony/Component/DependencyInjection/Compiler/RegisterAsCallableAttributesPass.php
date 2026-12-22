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

use Symfony\Component\DependencyInjection\Attribute\AsCallable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

use function symfony_rust_attribute_registration as acceptsAttributeRegistration;
use function symfony_rust_callable_idle as callableIdle;
use function symfony_rust_callable_methods as callableMethods;

/**
 * Records the #[AsCallable] attributes as the "container.callable_service" tag, on definitions that are autoconfigured and don't have the "container.ignore_attributes" tag.
 *
 * An abstract method is recorded as an autoconfiguration rule, so that it reaches every service implementing it the way #[Autoconfigure] does, through {@see ResolveInstanceofConditionalsPass}.
 * A method a class declares itself is tagged directly, so that a subclass overriding it without the attribute gets nothing, which is what reflection already says.
 *
 * {@see RegisterCallableServicesPass} turns the tag into the services and removes it.
 *
 * @internal
 */
final class RegisterAsCallableAttributesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        static $native;
        $native ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_attribute_registration') && \function_exists('symfony_rust_callable_methods') && \function_exists('symfony_rust_callable_idle');

        $definitions = $container->getDefinitions();
        if ($native && callableIdle($definitions)) {
            return;
        }

        $previousClass = $tags = null;
        foreach ($definitions as $definition) {
            $accepted = $native ? acceptsAttributeRegistration($definition) : null;
            if (!($accepted ?? ($definition->isAutoconfigured() && !$definition->hasTag('container.ignore_attributes')))) {
                continue;
            }

            if (!($r = $container->getReflectionClass($definition->getClass(), false))) {
                continue;
            }

            // Cache method metadata only. Inherited and abstract methods
            // still need a fresh attribute instance on each visit.
            $class = $native && \ReflectionClass::class === $r::class ? $r->getName() : null;
            if (null === $class || $class !== $previousClass) {
                $tags = null === $class ? null : callableMethods($class);
                $previousClass = null === $tags ? null : $class;
            }

            foreach ($tags ?? $r->getMethods() as $method) {
                if (null !== $tags) {
                    if (\is_array($method)) {
                        if (!$definition->isAbstract()) {
                            $definition->addTag(RegisterCallableServicesPass::TAG, $method);
                        }
                        continue;
                    }
                    $method = $r->getMethod($method);
                }

                if ($method->isConstructor() || $method->isDestructor()) {
                    continue;
                }

                if (!$attributes = $method->getAttributes(AsCallable::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                    continue;
                }

                if (!$method->isPublic()) {
                    throw new InvalidArgumentException(\sprintf('The "#[AsCallable]" attribute cannot be used on the non-public method "%s::%s()".', $r->name, $method->name));
                }

                $declaredBy = $method->getDeclaringClass()->name;
                $tag = ['method' => $method->name, 'declared_by' => $declaredBy];

                if ($method->isAbstract() || $declaredBy !== $r->name) {
                    $attribute = $attributes[0]->newInstance();

                    if (null !== $attribute->id || null !== $attribute->target) {
                        $kind = $method->isAbstract() ? 'abstract' : 'inherited';
                        $name = $method->name;
                        $action = $method->isAbstract() ? 'implementing' : 'inheriting';

                        throw new InvalidArgumentException(\sprintf('The "id" and "target" options of "#[AsCallable]" cannot be used on the '.$kind.' method "%s::%s()": every service '.$action.' it would claim them.', $declaredBy, $name));
                    }
                }

                if ($method->isAbstract()) {
                    $container->registerForAutoconfiguration($r->name)
                        ->addTag(RegisterCallableServicesPass::TAG, $tag + ['inherited' => true]);
                } elseif (!$definition->isAbstract()) {
                    $definition->addTag(RegisterCallableServicesPass::TAG, $tag);
                }
            }
        }
    }
}
