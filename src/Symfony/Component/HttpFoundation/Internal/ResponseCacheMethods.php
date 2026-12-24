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

if (!trait_exists(ResponseCacheMethods::class, false)) {
    /** @internal */
    trait ResponseCacheMethods
    {
        /**
         * Returns true if the response is marked as "immutable".
         *
         * @final
         */
        public function isImmutable(): bool
        {
            return $this->readCacheFlagScoped(true);
        }

        /**
         * Returns true if the response must be revalidated by shared caches once it has become stale.
         *
         * This method indicates that the response must not be served stale by a
         * cache in any circumstance without first revalidating with the origin.
         * When present, the TTL of the response should not be overridden to be
         * greater than the value provided by the origin.
         *
         * @final
         */
        public function mustRevalidate(): bool
        {
            return $this->readCacheFlagScoped(false);
        }
    }
}
