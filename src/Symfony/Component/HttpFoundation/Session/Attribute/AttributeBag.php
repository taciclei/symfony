<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Attribute;

/**
 * This class relates to session attribute storage.
 *
 * @implements \IteratorAggregate<string, mixed>
 */
class AttributeBag implements AttributeBagInterface, \IteratorAggregate, \Countable
{
    protected array $attributes = [];

    private string $name = 'attributes';
    private array $isolatedValues = [];
    private array $payloads = [];

    /**
     * @param string $storageKey The key used to store attributes in the session
     * @param bool   $isolate    Whether to deep-clone the values read from and passed to the bag, so that only values passed to set() are saved
     * @param bool   $debug      Whether to report changes saved without calling set() when $isolate is false
     */
    public function __construct(
        private string $storageKey = '_sf2_attributes',
        private bool $isolate = false,
        private bool $debug = false,
    ) {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $this->debug = symfony_rust_attribute_debug($isolate, $debug);

            return;
        }

        $this->debug = $debug && !$isolate;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function initialize(array &$attributes): void
    {
        $this->attributes = &$attributes;
        $this->isolatedValues = $this->payloads = [];
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function has(string $name): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_parameter_has($name, fn () => $this->attributes);
        }

        return \array_key_exists($name, $this->attributes);
    }

    public function get(string $name, mixed $default = null): mixed
    {
        if (self::class === static::class) {
            if (!\array_key_exists($name, $this->attributes)) {
                return $default;
            }
            if (!$this->isolate && !$this->debug) {
                return $this->attributes[$name];
            }
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_attribute_get($name, $default, [
                'attributes' => fn () => $this->attributes,
                'isolate' => fn () => $this->isolate,
                'debug' => fn () => $this->debug,
                'isolated' => fn () => $this->getIsolatedValue($name),
                'payloads' => fn () => $this->payloads,
                'remember' => function () use ($name): void { $this->payloads[$name] = self::getPayload($this->attributes[$name]); },
                'read' => fn () => $this->attributes[$name],
            ]);
        }

        if (!\array_key_exists($name, $this->attributes)) {
            return $default;
        }

        if ($this->isolate) {
            return $this->getIsolatedValue($name);
        }

        if ($this->debug && !\array_key_exists($name, $this->payloads)) {
            $this->payloads[$name] = self::getPayload($this->attributes[$name]);
        }

        return $this->attributes[$name];
    }

    public function set(string $name, mixed $value): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_attribute_set($value, [
                'isolate' => fn () => $this->isolate,
                'clone' => function () use ($name, $value): void { $this->attributes[$name] = self::deepClone($value); },
                'remember' => function () use ($name, $value): void { $this->isolatedValues[$name] = $value; },
                'assign' => function () use ($name, $value): void { $this->attributes[$name] = $value; },
                'forget' => function () use ($name): void { unset($this->isolatedValues[$name]); },
                'debug' => fn () => $this->debug,
                'payload' => function () use ($name, $value): void { $this->payloads[$name] = self::getPayload($value); },
            ]);

            return;
        }

        if ($this->isolate && (\is_array($value) || \is_object($value))) {
            $this->attributes[$name] = self::deepClone($value);
            $this->isolatedValues[$name] = $value;

            return;
        }

        $this->attributes[$name] = $value;
        unset($this->isolatedValues[$name]);

        if ($this->debug) {
            $this->payloads[$name] = self::getPayload($value);
        }
    }

    public function all(): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var string|null $name */
            $name = null;
            $value = null;
            $all = null;
            try {
                return symfony_rust_attribute_all([&$name, &$value, &$all], [
                    'isolate' => fn () => $this->isolate,
                    'debug' => fn () => $this->debug,
                    'attributes' => fn () => $this->attributes,
                    'payloads' => fn () => $this->payloads,
                    'append' => function () use (&$name, &$all): void { $all[$name] = $this->getIsolatedValue($name); },
                    'remember' => function () use (&$name, &$value): void { $this->payloads[$name] = self::getPayload($value); },
                ]);
            } finally {
                $name = $value = $all = null;
            }
        }

        if ($this->isolate) {
            $all = [];
            foreach ($this->attributes as $name => $value) {
                $all[$name] = $this->getIsolatedValue($name);
            }

            return $all;
        }

        if ($this->debug) {
            foreach ($this->attributes as $name => $value) {
                if (!\array_key_exists($name, $this->payloads)) {
                    $this->payloads[$name] = self::getPayload($value);
                }
            }
        }

        return $this->attributes;
    }

    public function replace(array $attributes): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var string|null $key */
            $key = null;
            $value = null;
            try {
                symfony_rust_attribute_replace($attributes, [&$key, &$value], [
                    'clear' => function (): void { $this->attributes = []; },
                    'reset' => function (): void { $this->isolatedValues = $this->payloads = []; },
                    'set' => function () use (&$key, &$value): void { $this->set($key, $value); },
                ]);
            } finally {
                $key = $value = null;
            }

            return;
        }

        $this->attributes = [];
        $this->isolatedValues = $this->payloads = [];
        foreach ($attributes as $key => $value) {
            $this->set($key, $value);
        }
    }

    public function remove(string $name): mixed
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $retval = null;
            try {
                return symfony_rust_attribute_remove($name, [&$retval], [
                    'attributes' => fn () => $this->attributes,
                    'isolated' => fn () => $this->isolatedValues,
                    'cached' => function () use ($name, &$retval): void { $retval = $this->isolatedValues[$name]; },
                    'read' => function () use ($name, &$retval): void { $retval = $this->attributes[$name]; },
                    'remove' => function () use ($name): void { unset($this->attributes[$name], $this->isolatedValues[$name], $this->payloads[$name]); },
                ]);
            } finally {
                $retval = null;
            }
        }

        $retval = null;
        if (\array_key_exists($name, $this->attributes)) {
            $retval = \array_key_exists($name, $this->isolatedValues) ? $this->isolatedValues[$name] : $this->attributes[$name];
            unset($this->attributes[$name], $this->isolatedValues[$name], $this->payloads[$name]);
        }

        return $retval;
    }

    public function clear(): mixed
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $return = null;
            try {
                return symfony_rust_attribute_clear([&$return], [
                    'isolated' => fn () => $this->isolatedValues,
                    'merge' => function () use (&$return): void { $return = array_replace($this->attributes, $this->isolatedValues); },
                    'read' => function () use (&$return): void { $return = $this->attributes; },
                    'clear' => function (): void { $this->attributes = []; },
                    'reset' => function (): void { $this->isolatedValues = $this->payloads = []; },
                ]);
            } finally {
                $return = null;
            }
        }

        $return = $this->isolatedValues ? array_replace($this->attributes, $this->isolatedValues) : $this->attributes;
        $this->attributes = [];
        $this->isolatedValues = $this->payloads = [];

        return $return;
    }

    /**
     * Returns an iterator for attributes.
     *
     * @return \ArrayIterator<string, mixed>
     */
    public function getIterator(): \ArrayIterator
    {
        return new
            /** @extends \ArrayIterator<string, mixed> */
            class($this->all()) extends \ArrayIterator {
                public function key(): string
                {
                    return (string) parent::key();
                }
            };
    }

    /**
     * Returns the number of attributes.
     */
    public function count(): int
    {
        return \count($this->attributes);
    }

    /**
     * Triggers a deprecation for each value changed since it was read or set without calling set() again.
     *
     * @internal
     */
    public function reportChangesWithoutSet(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $name = $payload = $current = null;
            try {
                symfony_rust_attribute_report([&$name, &$payload, &$current], [
                    'payloads' => fn () => $this->payloads,
                    'attributes' => fn () => $this->attributes,
                    'current' => function () use (&$name, &$current): void { $current = self::getPayload($this->attributes[$name]); },
                    'serialize_current' => static function () use (&$current) { return serialize($current); },
                    'serialize_payload' => static function () use (&$payload) { return serialize($payload); },
                    'publish' => function () use (&$name, &$current): void { $this->payloads[$name] = $current; },
                    'deprecate' => static function () use (&$name): void { trigger_deprecation('symfony/http-foundation', '8.2', 'Saving changes made to the value of session attribute "%s" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.', $name); },
                ]);
            } finally {
                $name = null;
                $payload = null;
                $current = null;
            }

            return;
        }

        foreach ($this->payloads as $name => $payload) {
            if (null === $payload || !\array_key_exists($name, $this->attributes)) {
                continue;
            }

            $current = self::getPayload($this->attributes[$name]);

            if ($current !== $payload && serialize($current) !== serialize($payload)) {
                $this->payloads[$name] = $current;
                trigger_deprecation('symfony/http-foundation', '8.2', 'Saving changes made to the value of session attribute "%s" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.', $name);
            }
        }
    }

    private function getIsolatedValue(string $name): mixed
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $value = null;
            try {
                return symfony_rust_attribute_isolated($name, [&$value], [
                    'isolated' => fn () => $this->isolatedValues,
                    'cached' => fn () => $this->isolatedValues[$name],
                    'read' => function () use ($name, &$value): void { $value = $this->attributes[$name]; },
                    'clone' => function () use ($name, &$value): void { $value = $this->isolatedValues[$name] = self::deepClone($value); },
                ]);
            } finally {
                $value = null;
            }
        }

        if (\array_key_exists($name, $this->isolatedValues)) {
            return $this->isolatedValues[$name];
        }

        $value = $this->attributes[$name];

        if (\is_array($value) || \is_object($value)) {
            $value = $this->isolatedValues[$name] = self::deepClone($value);
        }

        return $value;
    }

    private static function deepClone(array|object $value): array|object
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $payload = null;
            try {
                return symfony_rust_attribute_clone([
                    'encode' => static function () use ($value, &$payload): void { $payload = deepclone_to_array($value); },
                    'present' => static function () use (&$payload) { return \array_key_exists('value', $payload); },
                    'value' => static function () use (&$payload) { return $payload['value']; },
                    'decode' => static function () use (&$payload) { return deepclone_from_array($payload); },
                ]);
            } finally {
                $payload = null;
            }
        }

        $payload = deepclone_to_array($value);

        return \array_key_exists('value', $payload) ? $payload['value'] : deepclone_from_array($payload);
    }

    /**
     * Returns the deepclone payload of values that hold objects, null otherwise.
     */
    private static function getPayload(mixed $value): ?array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $payload = null;
            try {
                return symfony_rust_attribute_payload($value, [
                    'encode' => static function () use ($value, &$payload): bool {
                        try {
                            $payload = deepclone_to_array($value);
                        } catch (\DeepClone\NotInstantiableException) {
                            return false;
                        }

                        return true;
                    },
                    'present' => static function () use (&$payload) { return \array_key_exists('value', $payload); },
                    'payload' => static function () use (&$payload) { return $payload; },
                ]);
            } finally {
                $payload = null;
            }
        }

        if (!\is_array($value) && !\is_object($value)) {
            return null;
        }

        try {
            $payload = deepclone_to_array($value);
        } catch (\DeepClone\NotInstantiableException) {
            return null;
        }

        return \array_key_exists('value', $payload) ? null : $payload;
    }
}
