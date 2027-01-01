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

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(ResponseCacheMethods::class, false)) {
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
            return \defined('SYMFONY_RUST_ABI_1') ? $this->readCacheFlagScoped(true) : $this->headers->hasCacheControlDirective('immutable');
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
                return $this->readCacheFlagScoped(false);
            }

            return $this->headers->hasCacheControlDirective('must-revalidate') || $this->headers->hasCacheControlDirective('proxy-revalidate');
        }
    }
}
