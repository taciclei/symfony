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

use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

use function symfony_rust_placeholder_bindings as placeholderBindings;
use function symfony_rust_placeholder_parameters as placeholderParameters;
use function symfony_rust_placeholder_values as placeholderValues;

/**
 * Validates environment variable placeholders used in extension configuration with dummy values.
 *
 * @author Roland Franssen <franssen.roland@gmail.com>
 */
class ValidateEnvPlaceholdersPass implements CompilerPassInterface
{
    private const TYPE_FIXTURES = ['array' => [], 'bool' => false, 'float' => 0.0, 'int' => 0, 'string' => ''];

    // Functions bound at the original PHP call sites, shared with placeholder_values.rs.
    private const SEARCH = 1;
    private const PREFIX = 2;
    private const TYPE = 4;
    private const DEFAULT_CHAIN = 8;

    private array $extensionConfig = [];

    public function process(ContainerBuilder $container): void
    {
        $this->extensionConfig = [];

        if (!class_exists(BaseNode::class) || !$extensions = $container->getExtensions()) {
            return;
        }

        $resolvingBag = $container->getParameterBag();
        if (!$resolvingBag instanceof EnvPlaceholderParameterBag) {
            return;
        }

        static $enabled, $copied = false, $bound = 0, $checked = 0, $native = 0;
        $enabled ??= \extension_loaded('symfony_rust')
            && \function_exists('symfony_rust_placeholder_values')
            && \function_exists('symfony_rust_placeholder_bindings')
            && \function_exists('symfony_rust_placeholder_parameters');
        $parameters = $resolvingBag->all();
        $defaultBag = null;
        // The first nonempty constructor binds ParameterBag's numeric key check.
        if (!$enabled || ($parameters && (!$copied || !placeholderParameters($parameters)))) {
            $defaultBag = new ParameterBag($parameters);
            $copied = $copied || (bool) $parameters;
            $parameters = $defaultBag->all();
        }
        $envTypes = $resolvingBag->getProvidedTypes();
        $groups = $resolvingBag->getEnvPlaceholders() + $resolvingBag->getUnusedEnvPlaceholders();
        $batch = null;
        foreach ($groups as $env => $placeholders) {
            // Check each path only once PHP has resolved its namespaced calls.
            if ($bound !== $checked) {
                $native = $enabled ? placeholderBindings($bound) : 0;
                $checked = $bound;
            }
            if (null === $batch && $native) {
                $batch = placeholderValues($groups, [$parameters, $envTypes, self::TYPE_FIXTURES], $native) ?? [];
            }
            $values = $batch[$env] ?? $this->getPlaceholderValues($env, $defaultBag ??= new ParameterBag($parameters), $envTypes, $bound);

            foreach ($placeholders as $placeholder) {
                BaseNode::setPlaceholder($placeholder, $values);
            }
        }

        unset($groups, $batch);

        $processor = new Processor();

        foreach ($extensions as $name => $extension) {
            if (!($extension instanceof ConfigurationExtensionInterface || $extension instanceof ConfigurationInterface)
                || !$config = array_filter($container->getExtensionConfig($name))
            ) {
                // this extension has no semantic configuration or was not called
                continue;
            }

            $config = $resolvingBag->resolveValue($config);

            if ($extension instanceof ConfigurationInterface) {
                $configuration = $extension;
            } elseif (null === $configuration = $extension->getConfiguration($config, $container)) {
                continue;
            }

            $this->extensionConfig[$name] = $processor->processConfiguration($configuration, $config);
        }

        // placeholders that no definition references are about to be dropped,
        // while the configuration can still hold the ones of the nodes that resolve at compile time:
        // name their env var before they become unknown
        $names = [];
        foreach ($resolvingBag->getUnusedEnvPlaceholders() as $env => $placeholders) {
            foreach ($placeholders as $placeholder) {
                $names[$placeholder] = \sprintf('%%env(%s)%%', $env);
            }
        }

        if ($names) {
            $this->extensionConfig = $this->nameEnvPlaceholders($this->extensionConfig, $names);
        }

        $resolvingBag->clearUnusedEnvPlaceholders();
    }

    /**
     * @internal
     */
    public function getExtensionConfig(): array
    {
        try {
            return $this->extensionConfig;
        } finally {
            $this->extensionConfig = [];
        }
    }

    /**
     * @param array<string, list<string>> $envTypes
     *
     * @return array<string, mixed>
     */
    private function getPlaceholderValues(string $env, ParameterBag $defaultBag, array $envTypes, int &$bound): array
    {
        if (false === $i = strpos($env, ':')) {
            [$default, $defaultType] = $this->getParameterDefaultAndDefaultType("env($env)", $defaultBag);

            $bound |= self::SEARCH | (null === $default ? 0 : self::TYPE);

            return [$defaultType => $default];
        }

        $prefix = substr($env, 0, $i);
        $bound |= self::SEARCH | self::PREFIX;
        if ('default' === $prefix) {
            $parts = explode(':', $env);
            array_shift($parts); // Remove 'default' prefix
            $parameter = array_shift($parts); // Retrieve and remove parameter

            [$defaultParameter, $defaultParameterType] = $this->getParameterDefaultAndDefaultType($parameter, $defaultBag);

            $remaining = implode(':', $parts);
            $bound |= self::DEFAULT_CHAIN | (null === $defaultParameter ? 0 : self::TYPE);

            return [
                $defaultParameterType => $defaultParameter,
                ...$this->getPlaceholderValues($remaining, $defaultBag, $envTypes, $bound),
            ];
        }

        $values = [];
        foreach ($envTypes[$prefix] ?? ['string'] as $type) {
            $values[$type] = self::TYPE_FIXTURES[$type] ?? null;
        }

        return $values;
    }

    /**
     * @return array{0: mixed, 1: string}
     */
    private function getParameterDefaultAndDefaultType(string $name, ParameterBag $defaultBag): array
    {
        $default = $defaultBag->has($name) ? $defaultBag->get($name) : self::TYPE_FIXTURES['string'];
        $defaultType = null !== $default ? get_debug_type($default) : 'string';

        return [$default, $defaultType];
    }

    /**
     * @param array<string, string> $names
     */
    private function nameEnvPlaceholders(mixed $value, array $names): mixed
    {
        if (\is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[\is_string($k) ? strtr($k, $names) : $k] = $this->nameEnvPlaceholders($v, $names);
            }

            return $result;
        }

        return \is_string($value) ? strtr($value, $names) : $value;
    }
}
