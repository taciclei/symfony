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

use function symfony_rust_parameter_contains as containsDirective;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(CacheControlMethods::class, false)) {
    /** @internal */
    trait CacheControlMethods
    {
        /**
         * Returns true if the Cache-Control directive is defined.
         */
        public function hasCacheControlDirective(string $key): bool
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                /** @var string $map The declaring class selects the cache to read. */
                $map = self::DIRECTIVE_MAP;

                return containsDirective($this->{$map}, $key);
            }

            return $this->readDirectiveScoped($key, true);
        }

        /**
         * Returns a Cache-Control directive value by name.
         */
        public function getCacheControlDirective(string $key): bool|string|null
        {
            // The declaring class selects the map, including parent and reflection calls.
            return $this->{self::DIRECTIVE_MAP}[$key] ?? null;
        }
    }
}
