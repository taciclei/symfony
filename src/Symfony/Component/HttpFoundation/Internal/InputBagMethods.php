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

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(InputBagMethods::class, false)) {
    /**
     * @internal
     *
     * @template TInput of string|int|float|bool|null
     */
    trait InputBagMethods
    {
        /**
         * Returns a scalar input value by name.
         *
         * @template TDefault
         *
         * @param TDefault $default The default value if the input key does not exist
         *
         * @return TInput|(TDefault is \Stringable ? string : (TDefault is scalar|null ? TDefault : never))
         *
         * @throws \InvalidArgumentException if the default is an array, a resource or an object without a string representation
         * @throws BadRequestException       if the input contains a non-scalar value
         */
        public function get(string $key, mixed $default = null): string|int|float|bool|null
        {
            if (\defined('SYMFONY_RUST_ABI_1') || (null !== $default && !\is_scalar($default))) {
                return $this->readInputScoped($key, $default);
            }

            $value = parent::get($key, $this);
            if (null !== $value && $this !== $value && !\is_scalar($value) && !$value instanceof \Stringable) {
                throw new BadRequestException(\sprintf('Input value "%s" contains a non-scalar value.', $key));
            }

            return $this === $value ? $default : $value;
        }

        /**
         * Returns the input value converted to string.
         *
         * @throws BadRequestException if the input contains a non-scalar value
         */
        public function getString(string $key, string $default = ''): string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? $this->readStringScoped($key, $default) : (string) $this->get($key, $default);
        }
    }
}
