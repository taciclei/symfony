<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\UnexpectedValueException;
use Symfony\Component\HttpFoundation\Internal\ParameterBagConstructor;
use Symfony\Component\HttpFoundation\Internal\ParameterBagMethods;

use function symfony_rust_bag_contains as containsParameter;
use function symfony_rust_bag_integer as readInteger;
use function symfony_rust_parameter_array as readParameterArray;
use function symfony_rust_parameter_value as readParameter;

if (!\extension_loaded('symfony_rust') || !trait_exists(ParameterBagConstructor::class, false)) {
    require_once __DIR__.'/Internal/ParameterBagConstructor.php';
}

if (!\extension_loaded('symfony_rust') || !trait_exists(ParameterBagMethods::class, false)) {
    require_once __DIR__.'/Internal/ParameterBagMethods.php';
}

/**
 * ParameterBag is a container for key/value pairs.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @implements \IteratorAggregate<string, mixed>
 */
class ParameterBag implements \IteratorAggregate, \Countable
{
    use ParameterBagConstructor;
    use ParameterBagMethods;

    private function readArrayScoped(?string $key = null): array
    {
        if (\extension_loaded('symfony_rust')) {
            if (null !== $value = readParameterArray($this, $key)) {
                return $value;
            }

            return symfony_rust_parameter_all($key, fn () => $this->parameters, fn () => $this->parameters[$key] ?? [], static fn ($value) => throw new BadRequestException(\sprintf('Unexpected value for parameter "%s": expecting "array", got "%s".', $key, get_debug_type($value))));
        }

        if (null === $key) {
            return $this->parameters;
        }

        if (!\is_array($value = $this->parameters[$key] ?? [])) {
            throw new BadRequestException(\sprintf('Unexpected value for parameter "%s": expecting "array", got "%s".', $key, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Returns the parameter keys.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_keys(fn () => $this->parameters);
        }

        $keys = [];
        foreach ($this->parameters as $key => $value) {
            $keys[] = (string) $key;
        }

        return $keys;
    }

    /**
     * Replaces the current parameters by a new set.
     *
     * @param array<mixed> $parameters
     */
    public function replace(array $parameters = []): void
    {
        $this->parameters = $parameters;
    }

    /**
     * Adds parameters.
     *
     * @param array<mixed> $parameters
     */
    public function add(array $parameters = []): void
    {
        $this->parameters = array_replace($this->parameters, $parameters);
    }

    private function readValueScoped(string $key, mixed $default = null): mixed
    {
        if (\extension_loaded('symfony_rust')) {
            if (!\is_object($value = readParameter($this, $key, $default)) || $this !== $value) {
                return $value;
            }

            return symfony_rust_parameter_get($key, $default, fn () => $this->parameters);
        }

        return \array_key_exists($key, $this->parameters) ? $this->parameters[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->parameters[$key] = $value;
    }

    private function readPresenceScoped(string $key): bool
    {
        if (\extension_loaded('symfony_rust')) {
            if (null !== $present = containsParameter($this, $key)) {
                return $present;
            }

            return symfony_rust_parameter_has($key, fn () => $this->parameters);
        }

        return \array_key_exists($key, $this->parameters);
    }

    /**
     * Removes a parameter.
     */
    public function remove(string $key): void
    {
        unset($this->parameters[$key]);
    }

    /**
     * Returns the alphabetic characters of the parameter value.
     *
     * @throws UnexpectedValueException if the value cannot be converted to string
     */
    public function getAlpha(string $key, string $default = ''): string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_characters($this, $key, $default, '/[^[:alpha:]]/');
        }

        return preg_replace('/[^[:alpha:]]/', '', $this->getString($key, $default));
    }

    /**
     * Returns the alphabetic characters and digits of the parameter value.
     *
     * @throws UnexpectedValueException if the value cannot be converted to string
     */
    public function getAlnum(string $key, string $default = ''): string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_characters($this, $key, $default, '/[^[:alnum:]]/');
        }

        return preg_replace('/[^[:alnum:]]/', '', $this->getString($key, $default));
    }

    /**
     * Returns the digits of the parameter value.
     *
     * @throws UnexpectedValueException if the value cannot be converted to string
     */
    public function getDigits(string $key, string $default = ''): string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_characters($this, $key, $default, '/[^[:digit:]]/');
        }

        return preg_replace('/[^[:digit:]]/', '', $this->getString($key, $default));
    }

    /**
     * Returns the parameter as string.
     *
     * @throws UnexpectedValueException if the value cannot be converted to string
     */
    public function getString(string $key, string $default = ''): string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_string($this, $key, $default, static fn () => throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be converted to "string".', $key)));
        }

        $value = $this->get($key, $default);
        if (!\is_scalar($value) && !$value instanceof \Stringable) {
            throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be converted to "string".', $key));
        }

        return (string) $value;
    }

    /**
     * Returns the parameter value converted to integer.
     *
     * @throws UnexpectedValueException if the value cannot be converted to integer
     */
    public function getInt(string $key, int $default = 0): int
    {
        if (\extension_loaded('symfony_rust')) {
            if (null !== $value = readInteger($this, $key, $default)) {
                return $value;
            }

            return symfony_rust_parameter_convert($this, $key, $default, \FILTER_VALIDATE_INT, ['flags' => \FILTER_REQUIRE_SCALAR | \FILTER_NULL_ON_FAILURE], static fn () => throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be converted to "int".', $key)));
        }

        return $this->filter($key, $default, \FILTER_VALIDATE_INT, ['flags' => \FILTER_REQUIRE_SCALAR | \FILTER_NULL_ON_FAILURE]) ?? throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be converted to "int".', $key));
    }

    /**
     * Returns the parameter value converted to boolean.
     *
     * @throws UnexpectedValueException if the value cannot be converted to a boolean
     */
    public function getBoolean(string $key, bool $default = false): bool
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_convert($this, $key, $default, \FILTER_VALIDATE_BOOL, ['flags' => \FILTER_REQUIRE_SCALAR | \FILTER_NULL_ON_FAILURE], static fn () => throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be converted to "bool".', $key)));
        }

        return $this->filter($key, $default, \FILTER_VALIDATE_BOOL, ['flags' => \FILTER_REQUIRE_SCALAR | \FILTER_NULL_ON_FAILURE]) ?? throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be converted to "bool".', $key));
    }

    /**
     * Returns the parameter value converted to an enum.
     *
     * @template T of \BackedEnum
     *
     * @param class-string<T> $class
     * @param ?T              $default
     *
     * @return ?T
     *
     * @psalm-return ($default is null ? T|null : T)
     *
     * @throws UnexpectedValueException if the parameter value cannot be converted to an enum
     */
    public function getEnum(string $key, string $class, ?\BackedEnum $default = null): ?\BackedEnum
    {
        if (null === $value = $this->get($key)) {
            return $default;
        }

        try {
            return $class::from($value);
        } catch (\ValueError|\TypeError $e) {
            throw new UnexpectedValueException(\sprintf('Parameter "%s" cannot be converted to enum: ', $key).$e->getMessage().'.', $e->getCode(), $e);
        }
    }

    /**
     * Filter key.
     *
     * @param int                                              $filter  FILTER_* constant
     * @param int|array{flags?: int, options?: array|\Closure} $options Flags from FILTER_* constants, and a Closure when using FILTER_CALLBACK
     *
     * @see https://php.net/filter-var
     *
     * @throws UnexpectedValueException if the parameter value is a non-stringable object
     * @throws UnexpectedValueException if the parameter value is invalid and \FILTER_NULL_ON_FAILURE is not set
     */
    public function filter(string $key, mixed $default = null, int $filter = \FILTER_DEFAULT, mixed $options = []): mixed
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_filter($this, $key, $default, $filter, $options, [
                'scoped_filter' => static fn ($value, $filter, $options) => filter_var($value, $filter, $options),
                'object' => static fn () => throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be filtered.', $key)),
                'callback' => static fn ($value, $method) => throw new \InvalidArgumentException(\sprintf('A Closure must be passed to "%s()" when FILTER_CALLBACK is used, "%s" given.', $method, get_debug_type($value))),
                'result' => static fn () => throw new \UnexpectedValueException(\sprintf('Parameter value "%s" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.', $key)),
                'method' => __METHOD__,
            ]);
        }

        $value = $this->get($key, $default);

        // Always turn $options into an array - this allows filter_var option shortcuts.
        if (!\is_array($options)) {
            $options = ['flags' => $options];
        }

        // Add a convenience check for arrays.
        if (\is_array($value) && !isset($options['flags'])) {
            $options['flags'] = \FILTER_REQUIRE_ARRAY;
        }

        if (\is_object($value) && !$value instanceof \Stringable) {
            throw new UnexpectedValueException(\sprintf('Parameter value "%s" cannot be filtered.', $key));
        }

        if ((\FILTER_CALLBACK & $filter) && !(($options['options'] ?? null) instanceof \Closure)) {
            throw new \InvalidArgumentException(\sprintf('A Closure must be passed to "%s()" when FILTER_CALLBACK is used, "%s" given.', __METHOD__, get_debug_type($options['options'] ?? null)));
        }

        $options['flags'] ??= 0;
        $nullOnFailure = $options['flags'] & \FILTER_NULL_ON_FAILURE;
        $options['flags'] |= \FILTER_NULL_ON_FAILURE;

        $invalid = false;
        $forceArray = !\is_array($value) && ($options['flags'] & \FILTER_FORCE_ARRAY) && !($options['flags'] & \FILTER_REQUIRE_ARRAY);

        if (!$nullOnFailure && \is_array($value) && $value && !($options['flags'] & \FILTER_REQUIRE_SCALAR) && ($options['flags'] & (\FILTER_REQUIRE_ARRAY | \FILTER_FORCE_ARRAY))) {
            $options['flags'] &= ~(\FILTER_REQUIRE_ARRAY | \FILTER_FORCE_ARRAY);
            $value = self::filterArray($value, $filter, $options, $invalid);
        } else {
            if ($forceArray) {
                $options['flags'] &= ~\FILTER_FORCE_ARRAY;
            }

            $value = filter_var($value, $filter, $options);
            $invalid = null === $value;

            if ($forceArray) {
                $value = [$value];
            }
        }

        if (!$invalid || $nullOnFailure) {
            return $value;
        }

        throw new \UnexpectedValueException(\sprintf('Parameter value "%s" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.', $key));
    }

    /**
     * Filters the value of a parameter through a callback.
     *
     * Per FILTER_CALLBACK semantics, the callback receives the value cast to a string:
     * e.g. 42 arrives as "42", and a missing key with a null default arrives as "".
     *
     * An array value is mapped entry by entry, unless $flags is passed without FILTER_REQUIRE_ARRAY.
     *
     * @param \Closure(string): mixed                                                                               $callback
     * @param int-mask<\FILTER_REQUIRE_SCALAR, \FILTER_REQUIRE_ARRAY, \FILTER_FORCE_ARRAY, \FILTER_NULL_ON_FAILURE> $flags
     */
    public function filterCallback(string $key, \Closure $callback, mixed $default = null, int $flags = 0): mixed
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_parameter_callback($this, $key, $callback, $default, $flags, \FILTER_CALLBACK);
        }

        $options = ['options' => $callback];

        if ($flags) {
            $options['flags'] = $flags;
        }

        return $this->filter($key, $default, \FILTER_CALLBACK, $options);
    }

    /**
     * Returns an iterator for parameters.
     *
     * @return \ArrayIterator<string, mixed>
     */
    public function getIterator(): \ArrayIterator
    {
        return new
            /** @extends \ArrayIterator<string, mixed> */
            class($this->parameters) extends \ArrayIterator {
                public function key(): string
                {
                    return (string) parent::key();
                }
            };
    }

    /**
     * Returns the number of parameters.
     */
    public function count(): int
    {
        return \count($this->parameters);
    }

    private static function filterArray(array $value, int $filter, array $options, bool &$invalid, array &$references = []): array
    {
        foreach ($value as $key => $item) {
            if (!\is_array($item)) {
                $value[$key] = filter_var($item, $filter, $options);
                $invalid = $invalid || null === $value[$key];
                continue;
            }

            $id = \ReflectionReference::fromArrayElement($value, $key)?->getId();
            if (null !== $id && isset($references[$id])) {
                continue;
            }
            if (null !== $id) {
                $references[$id] = true;
            }

            $value[$key] = self::filterArray($item, $filter, $options, $invalid, $references);

            if (null !== $id) {
                unset($references[$id]);
            }
        }

        return $value;
    }
}
