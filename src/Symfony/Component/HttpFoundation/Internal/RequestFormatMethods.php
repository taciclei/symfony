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

use function symfony_rust_preferred_resolve as resolvePreferred;
use function symfony_rust_route_resolve as resolveRoute;
use function symfony_rust_suffix_resolve as resolveSuffix;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

// OPcache can preload Request before the native methods are available.
if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(RequestFormatMethods::class, false)) {
    /** @internal */
    trait RequestFormatMethods
    {
        /**
         * Gets the format associated with the structured syntax suffix of the mime type.
         *
         * Unlike getFormat(), registered formats take no part in the resolution: only
         * the "+suffix" of an "application/*" mime type is considered, e.g.
         * "application/vnd.api+json" -> "json". Use it when the underlying
         * serialization format matters more than the registered alias.
         *
         * @see https://datatracker.ietf.org/doc/html/rfc6839
         */
        public static function getStructuredSuffixFormat(?string $mimeType): ?string
        {
            if (!$mimeType) {
                return null;
            }

            if (\defined('SYMFONY_RUST_ABI_1')) {
                return resolveSuffix($mimeType);
            }

            return self::readStructuredSuffixScoped($mimeType);
        }

        /**
         * Gets the request format.
         *
         * Here is the process to determine the format:
         *
         *  * format defined by the user (with setRequestFormat())
         *  * _format request attribute
         *  * $default
         *
         * @see getPreferredFormat
         */
        public function getRequestFormat(?string $default = 'html'): ?string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? resolveRoute($default) : $this->readRequestFormatScoped($default);
        }

        /**
         * Gets the preferred format for the response by inspecting, in the following order:
         *   * the request format set using setRequestFormat;
         *   * the values of the Accept HTTP header.
         *
         * Note that if you use this method, you should send the "Vary: Accept" header
         * in the response to prevent any issues with intermediary HTTP caches.
         */
        public function getPreferredFormat(?string $default = 'html'): ?string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? resolvePreferred($default) : $this->readPreferredFormatScoped($default);
        }
    }
}
