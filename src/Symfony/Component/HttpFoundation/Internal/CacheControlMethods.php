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

if (!trait_exists(CacheControlMethods::class, false)) {
    /** @internal */
    trait CacheControlMethods
    {
        /**
         * Returns true if the Cache-Control directive is defined.
         */
        public function hasCacheControlDirective(string $key): bool
        {
            return $this->readDirectiveScoped($key, true);
        }

        /**
         * Returns a Cache-Control directive value by name.
         */
        public function getCacheControlDirective(string $key): bool|string|null
        {
            return $this->readDirectiveScoped($key, false);
        }
    }
}
