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

if (!trait_exists(InputBagMethods::class, false)) {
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
         * @template TDefault of string|int|float|bool|null
         *
         * @param TDefault $default The default value if the input key does not exist
         *
         * @return TDefault|TInput
         *
         * @throws BadRequestException if the input contains a non-scalar value
         */
        public function get(string $key, mixed $default = null): string|int|float|bool|null
        {
            return $this->readInputScoped($key, $default);
        }
    }
}
