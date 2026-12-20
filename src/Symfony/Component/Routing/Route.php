<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing;

use function array_map as mapRules;
use function symfony_rust_route_host as plainHost;
use function symfony_rust_route_map_builtin as usesBuiltinMap;
use function symfony_rust_route_methods as upperMethods;
use function symfony_rust_route_path as normalizePath;
use function symfony_rust_route_path_builtin as usesBuiltinPatternFunctions;
use function symfony_rust_route_requirement as stripRequirement;
use function symfony_rust_route_scheme as matchesScheme;
use function symfony_rust_route_scheme_builtin as usesBuiltinScheme;
use function symfony_rust_route_schemes as lowerSchemes;
use function symfony_rust_route_values as applyRouteValues;

/**
 * A Route describes a route and its parameters.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Tobias Schultze <http://tobion.de>
 */
class Route
{
    private string $path = '/';
    private string $host = '';
    private array $schemes = [];
    private array $methods = [];
    private array $defaults = [];
    private array $requirements = [];
    private array $options = [];
    private string $condition = '';
    private ?CompiledRoute $compiled = null;

    /**
     * Constructor.
     *
     * Available options:
     *
     *  * compiler_class: A class name able to compile this route instance (RouteCompiler by default)
     *  * utf8:           Whether UTF-8 matching is enforced or not
     *
     * @param string                    $path         The path pattern to match
     * @param array                     $defaults     An array of default parameter values
     * @param array<string|\Stringable> $requirements An array of requirements for parameters (regexes)
     * @param array                     $options      An array of options
     * @param string|null               $host         The host pattern to match
     * @param string|string[]           $schemes      A required URI scheme or an array of restricted schemes
     * @param string|string[]           $methods      A required HTTP method or an array of restricted methods
     * @param string|null               $condition    A condition that should evaluate to true for the route to match
     */
    public function __construct(string $path, array $defaults = [], array $requirements = [], array $options = [], ?string $host = '', string|array $schemes = [], string|array $methods = [], ?string $condition = '')
    {
        $this->setPath($path);
        $this->addDefaults($defaults);
        $this->addRequirements($requirements);
        $this->setOptions($options);
        $this->setHost($host);
        $this->setSchemes($schemes);
        $this->setMethods($methods);
        $this->setCondition($condition);
    }

    public function __serialize(): array
    {
        return [
            'path' => $this->path,
            'host' => $this->host,
            'defaults' => $this->defaults,
            'requirements' => $this->requirements,
            'options' => $this->options,
            'schemes' => $this->schemes,
            'methods' => $this->methods,
            'condition' => $this->condition,
            'compiled' => $this->compiled,
        ];
    }

    public function __unserialize(array $data): void
    {
        if (($data['path'] ?? null) instanceof \Stringable
            || ($data['host'] ?? null) instanceof \Stringable
            || ($data['condition'] ?? null) instanceof \Stringable
        ) {
            throw new \BadMethodCallException('Cannot unserialize '.self::class);
        }

        $this->path = $data['path'];
        $this->host = $data['host'];
        $this->defaults = $data['defaults'];
        $this->requirements = $data['requirements'];
        $this->options = $data['options'];
        $this->schemes = $data['schemes'];
        $this->methods = $data['methods'];

        if (isset($data['condition'])) {
            $this->condition = $data['condition'];
        }
        if (isset($data['compiled'])) {
            $this->compiled = $data['compiled'];
        }
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return $this
     */
    public function setPath(string $pattern): static
    {
        static $builtin;

        if ($builtin && null !== $path = normalizePath($pattern)) {
            $this->path = $path;
        } else {
            // Let PHP bind strpbrk, trim and ltrim before reusing the builtins.
            $pattern = $this->extractInlineDefaultsAndRequirements($pattern, $builtin ?? false);

            // A single leading slash prevents a network path such as //domain.com/path.
            $this->path = ($builtin ? normalizePath($pattern) : null) ?? '/'.ltrim(trim($pattern), '/');
            $builtin ??= \extension_loaded('symfony_rust') && usesBuiltinPatternFunctions();
        }
        $this->compiled = null;

        return $this;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * @return $this
     */
    public function setHost(?string $pattern): static
    {
        static $builtin;

        if ($builtin) {
            $this->host = plainHost($pattern) ?? $this->extractInlineDefaultsAndRequirements((string) $pattern, true);
        } else {
            $this->host = $this->extractInlineDefaultsAndRequirements((string) $pattern);
            $builtin ??= \extension_loaded('symfony_rust') && usesBuiltinPatternFunctions();
        }
        $this->compiled = null;

        return $this;
    }

    /**
     * Returns the lowercased schemes this route is restricted to.
     * So an empty array means that any scheme is allowed.
     *
     * @return string[]
     */
    public function getSchemes(): array
    {
        return $this->schemes;
    }

    /**
     * Sets the schemes (e.g. 'https') this route is restricted to.
     * So an empty array means that any scheme is allowed.
     *
     * @param string|string[] $schemes The scheme or an array of schemes
     *
     * @return $this
     */
    public function setSchemes(string|array $schemes): static
    {
        static $builtin = \extension_loaded('symfony_rust') && usesBuiltinMap();

        if (!$builtin) {
            $this->schemes = array_map('strtolower', (array) $schemes);
        } elseif ([] === $schemes) {
            $this->schemes = $schemes;
        } else {
            $this->schemes = lowerSchemes($schemes) ?? mapRules('strtolower', (array) $schemes);
        }
        $this->compiled = null;

        return $this;
    }

    /**
     * Checks if a scheme requirement has been set.
     */
    public function hasScheme(string $scheme): bool
    {
        static $native;
        if ($native && null !== $matches = matchesScheme($scheme, $this)) {
            return $matches;
        }

        $native ??= \extension_loaded('symfony_rust') && usesBuiltinScheme();

        return \in_array(strtolower($scheme), $this->schemes, true);
    }

    /**
     * Returns the uppercased HTTP methods this route is restricted to.
     * So an empty array means that any method is allowed.
     *
     * @return string[]
     */
    public function getMethods(): array
    {
        return $this->methods;
    }

    /**
     * Sets the HTTP methods (e.g. 'POST') this route is restricted to.
     * So an empty array means that any method is allowed.
     *
     * @param string|string[] $methods The method or an array of methods
     *
     * @return $this
     */
    public function setMethods(string|array $methods): static
    {
        static $builtin = \extension_loaded('symfony_rust') && usesBuiltinMap();

        if (!$builtin) {
            $this->methods = array_map('strtoupper', (array) $methods);
        } elseif ([] === $methods) {
            $this->methods = $methods;
        } else {
            $this->methods = upperMethods($methods) ?? mapRules('strtoupper', (array) $methods);
        }
        $this->compiled = null;

        return $this;
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return $this
     */
    public function setOptions(array $options): static
    {
        $this->options = [
            'compiler_class' => RouteCompiler::class,
        ];

        if (\extension_loaded('symfony_rust') && applyRouteValues($options)) {
            return $this;
        }

        return $this->addOptions($options);
    }

    /**
     * @return $this
     */
    public function addOptions(array $options): static
    {
        if (!$options) {
            $this->compiled = null;

            return $this;
        }
        if (!\extension_loaded('symfony_rust') || !applyRouteValues($options)) {
            foreach ($options as $name => $option) {
                $this->options[$name] = $option;
            }
            $this->compiled = null;
        }

        return $this;
    }

    /**
     * Sets an option value.
     *
     * @return $this
     */
    public function setOption(string $name, mixed $value): static
    {
        $this->options[$name] = $value;
        $this->compiled = null;

        return $this;
    }

    /**
     * Returns the option value or null when not found.
     */
    public function getOption(string $name): mixed
    {
        return $this->options[$name] ?? null;
    }

    public function hasOption(string $name): bool
    {
        return \array_key_exists($name, $this->options);
    }

    public function getDefaults(): array
    {
        return $this->defaults;
    }

    /**
     * @return $this
     */
    public function setDefaults(array $defaults): static
    {
        $this->defaults = [];

        if (!isset($defaults['_locale']) && \extension_loaded('symfony_rust') && applyRouteValues($defaults)) {
            return $this;
        }

        return $this->addDefaults($defaults);
    }

    /**
     * @return $this
     */
    public function addDefaults(array $defaults): static
    {
        if (isset($defaults['_locale']) && $this->isLocalized()) {
            unset($defaults['_locale']);
        }

        if (!$defaults) {
            $this->compiled = null;

            return $this;
        }
        if (!\extension_loaded('symfony_rust') || !applyRouteValues($defaults)) {
            foreach ($defaults as $name => $default) {
                $this->defaults[$name] = $default;
            }
            $this->compiled = null;
        }

        return $this;
    }

    public function getDefault(string $name): mixed
    {
        return $this->defaults[$name] ?? null;
    }

    public function hasDefault(string $name): bool
    {
        return \array_key_exists($name, $this->defaults);
    }

    /**
     * @return $this
     */
    public function setDefault(string $name, mixed $default): static
    {
        if ('_locale' === $name && $this->isLocalized()) {
            return $this;
        }

        $this->defaults[$name] = $default;
        $this->compiled = null;

        return $this;
    }

    public function getRequirements(): array
    {
        return $this->requirements;
    }

    /**
     * @return $this
     */
    public function setRequirements(array $requirements): static
    {
        $this->requirements = [];

        if (!isset($requirements['_locale']) && \extension_loaded('symfony_rust') && applyRouteValues($requirements)) {
            return $this;
        }

        return $this->addRequirements($requirements);
    }

    /**
     * @return $this
     */
    public function addRequirements(array $requirements): static
    {
        if (!$requirements) {
            $this->compiled = null;

            return $this;
        }
        if (isset($requirements['_locale']) && $this->isLocalized()) {
            unset($requirements['_locale']);
        }

        if (!\extension_loaded('symfony_rust') || !applyRouteValues($requirements)) {
            foreach ($requirements as $key => $regex) {
                $this->requirements[$key] = $this->sanitizeRequirement($key, $regex);
            }
            $this->compiled = null;
        }

        return $this;
    }

    public function getRequirement(string $key): ?string
    {
        return $this->requirements[$key] ?? null;
    }

    public function hasRequirement(string $key): bool
    {
        return \array_key_exists($key, $this->requirements);
    }

    /**
     * @return $this
     */
    public function setRequirement(string $key, string $regex): static
    {
        if ('_locale' === $key && $this->isLocalized()) {
            return $this;
        }

        $this->requirements[$key] = $this->sanitizeRequirement($key, $regex);
        $this->compiled = null;

        return $this;
    }

    public function getCondition(): string
    {
        return $this->condition;
    }

    /**
     * @return $this
     */
    public function setCondition(?string $condition): static
    {
        $this->condition = (string) $condition;
        $this->compiled = null;

        return $this;
    }

    /**
     * Adds a condition, combined with the existing one using "and".
     *
     * @return $this
     */
    public function addCondition(string $condition): static
    {
        if ('' === $condition) {
            return $this;
        }

        return $this->setCondition('' === $this->condition ? $condition : \sprintf('(%s) and (%s)', $this->condition, $condition));
    }

    /**
     * Compiles the route.
     *
     * @throws \LogicException If the Route cannot be compiled because the
     *                         path or host pattern is invalid
     *
     * @see RouteCompiler which is responsible for the compilation process
     */
    public function compile(): CompiledRoute
    {
        if (null !== $this->compiled) {
            return $this->compiled;
        }

        $class = $this->getOption('compiler_class');

        return $this->compiled = $class::compile($this);
    }

    private function extractInlineDefaultsAndRequirements(string $pattern, bool $inline = false): string
    {
        if (!$inline && false === strpbrk($pattern, '?<:')) {
            return $pattern;
        }

        $mapping = $this->getDefault('_route_mapping') ?? [];

        $pattern = preg_replace_callback('/
            \{
                (!?)
                ([\w\x80-\xFF]++)      # The variable name (e.g. "id" or "slug")
                (
                :                      # Match the colon for mapping
                ([\w\x80-\xFF]++)      # The controller argument mapped to
                (\.[\w\x80-\xFF]++)?   # Optional property path
            )?
            (<.*?>)?                   # The requirement
            (\?[^\}]*+)?               # The default value
            \}
            /x',
            function ($m) use (&$mapping) {
                if (isset($m[7][0])) {
                    $this->setDefault($m[2], '?' !== $m[7] ? substr($m[7], 1) : null);
                }
                if (isset($m[6][0])) {
                    $this->setRequirement($m[2], substr($m[6], 1, -1));
                }
                if (isset($m[4][0])) {
                    $mapping[$m[2]] = isset($m[5][0]) ? [$m[4], substr($m[5], 1)] : $m[4];
                }

                return '{'.$m[1].$m[2].'}';
            }, $pattern);

        if ($mapping) {
            $this->setDefault('_route_mapping', $mapping);
        }

        return $pattern;
    }

    private function sanitizeRequirement(string $key, string $regex): string
    {
        // Bind each conditional string function in PHP on first use.
        static $sites = \extension_loaded('symfony_rust') ? 0 : -1;

        if (0 <= $sites && \is_string($body = stripRequirement($regex, $sites))) {
            $regex = $body;
        } else {
            $sites = $body ?? -1;

            if ('' !== $regex) {
                if ('^' === $regex[0]) {
                    $regex = substr($regex, 1);
                } elseif (str_starts_with($regex, '\\A')) {
                    $regex = substr($regex, 2);
                }
            }

            if (str_ends_with($regex, '$')) {
                $regex = substr($regex, 0, -1);
            } elseif (\strlen($regex) - 2 === strpos($regex, '\\z')) {
                $regex = substr($regex, 0, -2);
            }
        }

        if ('' === $regex) {
            throw new \InvalidArgumentException(\sprintf('Routing requirement for "%s" cannot be empty.', $key));
        }

        return $regex;
    }

    private function isLocalized(): bool
    {
        return isset($this->defaults['_locale']) && isset($this->defaults['_canonical_route']) && ($this->requirements['_locale'] ?? null) === preg_quote($this->defaults['_locale']);
    }
}
