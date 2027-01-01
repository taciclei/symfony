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

use function symfony_rust_body_read as readBody;
use function symfony_rust_network_read as readNetwork;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(RequestDataMethods::class, false)) {
    /** @internal */
    trait RequestDataMethods
    {
        /**
         * Returns the client IP addresses.
         *
         * In the returned array the most trusted IP address is first, and the
         * least trusted one last. The "real" client IP address is the last one,
         * but this is also the least trusted one. Trusted proxies are stripped.
         *
         * Use this method carefully; you should use getClientIp() instead.
         *
         * @see getClientIp()
         */
        public function getClientIps(): array
        {
            if (\defined('SYMFONY_RUST_ABI_1') && $this !== $ips = readNetwork($this, 'clients')) {
                return $ips;
            }

            return $this->readClientIpsScoped();
        }

        /**
         * Returns the request body content.
         *
         * @param bool $asResource If true, a resource will be returned
         *
         * @return string|resource
         *
         * @psalm-return ($asResource is true ? resource : string)
         */
        public function getContent(bool $asResource = false)
        {
            if (\defined('SYMFONY_RUST_ABI_1') && null !== $value = readBody($this, $asResource)) {
                return true === $value ? $this->readInputContent() : $value;
            }

            return $this->readContentScoped($asResource);
        }

        /**
         * Checks whether the client browser prefers safe content or not according to RFC8674.
         *
         * @see https://tools.ietf.org/html/rfc8674
         */
        public function preferSafeContent(): bool
        {
            return $this->readSafeContentScoped();
        }
    }
}
