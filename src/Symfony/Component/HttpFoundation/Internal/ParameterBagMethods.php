<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Internal;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;

use function symfony_rust_parameter_array as readParameterArray;

// The extension supplies this trait, except for the classes that OPcache preloads.
if (\defined('SYMFONY_RUST_ABI_1') && !trait_exists(ParameterBagMethods::class, false)) {
    /** @internal */
    trait PreloadedParameterBagMethods
    {
        /**
         * Returns the parameters.
         *
         * @param string|null $key The name of the parameter to return or null to get them all
         *
         * @return array<mixed>
         *
         * @throws BadRequestException if the value is not an array
         */
        public function all(?string $key = null): array
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (null !== $value = readParameterArray($this, $key)) {
                    return $value;
                }
            } elseif (null === $key) {
                return $this->parameters;
            }

            return $this->readArrayScoped($key);
        }

        public function get(string $key, mixed $default = null): mixed
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                return $this->readValueScoped($key, $default);
            }

            return \array_key_exists($key, $this->parameters) ? $this->parameters[$key] : $default;
        }

        /**
         * Returns true if the parameter is defined.
         */
        public function has(string $key): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? $this->readPresenceScoped($key) : \array_key_exists($key, $this->parameters);
        }
    }

    class_alias(__NAMESPACE__.'\PreloadedParameterBagMethods', ParameterBagMethods::class);
}

// Without the extension, these methods are called too often to look for it each time.
if (!trait_exists(ParameterBagMethods::class, false)) {
    /** @internal */
    trait ParameterBagMethods
    {
        /**
         * Returns the parameters.
         *
         * @param string|null $key The name of the parameter to return or null to get them all
         *
         * @return array<mixed>
         *
         * @throws BadRequestException if the value is not an array
         */
        public function all(?string $key = null): array
        {
            if (null === $key) {
                return $this->parameters;
            }

            if (!\is_array($value = $this->parameters[$key] ?? [])) {
                throw new BadRequestException(\sprintf('Unexpected value for parameter "%s": expecting "array", got "%s".', $key, get_debug_type($value)));
            }

            return $value;
        }

        public function get(string $key, mixed $default = null): mixed
        {
            if (\array_key_exists($key, $this->parameters)) {
                return $this->parameters[$key];
            }

            return \defined('SYMFONY_RUST_ABI_1') ? $this->readValueScoped($key, $default) : $default;
        }

        /**
         * Returns true if the parameter is defined.
         */
        public function has(string $key): bool
        {
            return \array_key_exists($key, $this->parameters);
        }
    }
}
