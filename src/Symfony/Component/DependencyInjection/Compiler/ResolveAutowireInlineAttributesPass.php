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

use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\VarExporter\ProxyHelper;

use function symfony_rust_autowire_inline as inlineArguments;
use function symfony_rust_binding_leaf as hasNoBindingChildren;

/**
 * Inspects existing autowired services for {@see AutowireInline} attributes and registers the definitions for reuse.
 *
 * @author Ismail Özgün Turan <oezguen.turan@dadadev.com>
 */
class ResolveAutowireInlineAttributesPass extends AbstractRecursivePass
{
    protected bool $skipScalars = true;

    private int $counter;

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        static $enabled;
        $native = ($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_autowire_inline') && \function_exists('symfony_rust_binding_leaf'))
            && self::class === static::class && ContainerBuilder::class === $this->container::class;
        if (!$native || !$value instanceof Definition || Definition::class !== $value::class || !hasNoBindingChildren($value)) {
            $value = parent::processValue($value, $isRoot);
        }

        if (!$value instanceof Definition || !$value->isAutowired() || !$value->getClass() || $value->hasTag('container.ignore_attributes')) {
            return $value;
        }

        if ($isRoot) {
            $this->counter = 0;
        }

        $isChildDefinition = $value instanceof ChildDefinition;

        try {
            $constructor = $this->getConstructor($value, false);
        } catch (RuntimeException) {
            return $value;
        }

        if ($constructor) {
            $arguments = $this->registerAutowireInlineAttributes($constructor, $value->getArguments(), $isChildDefinition, $native);

            if ($arguments !== $value->getArguments()) {
                $value->setArguments($arguments);
            }
        }

        $methodCalls = $value->getMethodCalls();

        foreach ($methodCalls as $i => $call) {
            [$method, $arguments] = $call;

            try {
                $method = $this->getReflectionMethod($value, $method);
            } catch (RuntimeException) {
                continue;
            }

            $arguments = $this->registerAutowireInlineAttributes($method, $arguments, $isChildDefinition, $native);

            if ($arguments !== $call[1]) {
                $methodCalls[$i][1] = $arguments;
            }
        }

        if ($methodCalls !== $value->getMethodCalls()) {
            $value->setMethodCalls($methodCalls);
        }

        return $value;
    }

    private function registerAutowireInlineAttributes(\ReflectionFunctionAbstract $method, array $arguments, bool $isChildDefinition, bool $native): array
    {
        $plan = $native ? inlineArguments($method, $arguments, $isChildDefinition) : null;
        if ([] === $plan) {
            // Preserve the error from an uninitialized ContainerBuilder.
            $this->container->getParameterBag();

            return $arguments;
        }

        $parameters = $method->getParameters();

        if ($method->isVariadic()) {
            array_pop($parameters);
        }
        $paramResolverContainer = new ContainerBuilder($this->container->getParameterBag());

        // A null source needs reflection. Explicit attributes stay in the PHP array.
        foreach ($plan ?? $parameters as $index => $source) {
            $parameter = null === $plan ? $source : $parameters[$index];
            if ($isChildDefinition) {
                $index = 'index_'.$index;
            }

            if (null !== $plan) {
                $attribute = null === $source ? null : $arguments[$source];
            } elseif (\array_key_exists('$'.$parameter->name, $arguments) || (\array_key_exists($index, $arguments) && '' !== $arguments[$index])) {
                $attribute = \array_key_exists('$'.$parameter->name, $arguments) ? $arguments['$'.$parameter->name] : $arguments[$index];
                if (!$attribute instanceof AutowireInline) {
                    continue;
                }
            } else {
                $attribute = null;
            }

            if (null === $attribute) {
                if (!$attribute = $parameter->getAttributes(AutowireInline::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null) {
                    continue;
                }
                $attribute = $attribute->newInstance();
            }

            $type = ProxyHelper::exportType($parameter, true);

            if (!$type && isset($arguments[$index])) {
                continue;
            }

            $definition = $attribute->buildDefinition($attribute->value, $type, $parameter);

            $paramResolverContainer->setDefinition('.autowire_inline', $definition);
            (new ResolveParameterPlaceHoldersPass(false, false))->process($paramResolverContainer);

            $id = '.autowire_inline.'.$this->currentId.'.'.++$this->counter;

            $this->container->setDefinition($id, $definition);
            $arguments[$isChildDefinition ? '$'.$parameter->name : $index] = new Reference($id);

            if ($definition->isAutowired()) {
                $this->processValue($definition);
            }
        }

        return $arguments;
    }
}
