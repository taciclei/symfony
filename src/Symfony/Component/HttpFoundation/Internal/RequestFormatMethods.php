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

use function symfony_rust_preferred_read as readPreferred;

// OPcache can preload Request before the native methods are available.
if (!trait_exists(RequestFormatMethods::class, false)) {
    /** @internal */
    trait RequestFormatMethods
    {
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
            return $this->readRequestFormatScoped($default);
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
            if (\extension_loaded('symfony_rust') && self::class === static::class) {
                if ($format = $this->preferredFormat ?? null) {
                    return $format;
                }
                if (false !== $format = readPreferred($this, $default, self::STRUCTURED_SUFFIX_FORMATS)) {
                    return $format;
                }
            }

            return $this->readPreferredFormatScoped($default);
        }
    }
}
