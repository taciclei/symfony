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
            if (\extension_loaded('symfony_rust') && null !== $value = readParameterArray($this, $key)) {
                return $value;
            }

            return $this->readArrayScoped($key);
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->readValueScoped($key, $default);
        }

        /**
         * Returns true if the parameter is defined.
         */
        public function has(string $key): bool
        {
            return $this->readPresenceScoped($key);
        }
    }
}
