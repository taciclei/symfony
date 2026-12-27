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

use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\IpUtils;

use function symfony_rust_network_read as readNetwork;

// With the extension, class_alias() gives this trait the name that the class uses.
if (\defined('SYMFONY_RUST_ABI_1') && !trait_exists(RequestNetworkMethods::class, false)) {
    /** @internal */
    trait NativeRequestNetworkMethods
    {
        /**
         * Indicates whether this request originated from a trusted proxy.
         *
         * This can be useful to determine whether or not to trust the
         * contents of a proxy-specific header.
         */
        public function isFromTrustedProxy(): bool
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if ($this !== $trusted = readNetwork($this, 'trusted')) {
                    return $trusted;
                }
            }

            // same condition as in getSubRequestTrustedHeaderSet(), without the call since this method is called many times per request
            if ('127.0.0.1' === $this->server->get('REMOTE_ADDR') && $this->server->has(self::SUB_REQUEST_TRUSTED_HEADER_SET)) {
                $this->server->get(self::SUB_REQUEST_TRUSTED_HEADER_SET);

                return true;
            }

            return self::$trustedProxies && IpUtils::checkIp($this->server->get('REMOTE_ADDR', ''), self::$trustedProxies);
        }

        /**
         * Checks whether the request is secure or not.
         *
         * This method can read the client protocol from the "X-Forwarded-Proto" header
         * when trusted proxies were set via "setTrustedProxies()".
         *
         * The "X-Forwarded-Proto" header must contain the protocol: "https" or "http".
         */
        public function isSecure(): bool
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if ($this !== $secure = readNetwork($this, 'secure')) {
                    return $secure;
                }
            }

            if ($this->isFromTrustedProxy() && $proto = $this->getTrustedValues(self::HEADER_X_FORWARDED_PROTO)) {
                return \in_array(strtolower($proto[0]), ['https', 'on', 'ssl', '1'], true);
            }

            $https = $this->server->get('HTTPS');

            return $https && (!\is_string($https) || 'off' !== strtolower($https));
        }

        /**
         * Returns the host name.
         *
         * This method can read the client host name from the "X-Forwarded-Host" header
         * when trusted proxies were set via "setTrustedProxies()".
         *
         * The "X-Forwarded-Host" header must contain the client host name.
         *
         * @throws SuspiciousOperationException when the host name is invalid or not trusted
         */
        public function getHost(): string
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if ($this !== $name = readNetwork($this, 'host')) {
                    return $name;
                }
            }

            if ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
                $host = $host[0];
            } else {
                $host = $this->headers->get('HOST') ?: $this->server->get('SERVER_NAME') ?: $this->server->get('SERVER_ADDR', '');
            }

            // trim and remove port number from host
            // host is lowercase as per RFC 952/2181
            $host = strtolower(preg_replace('/:\d+$/', '', trim($host)));

            // the host can come from the user (HTTP_HOST and depending on the configuration, SERVER_NAME too can come from the user)
            if ($host && !self::isHostValid($host)) {
                if (!$this->isHostValid) {
                    return '';
                }
                $this->isHostValid = false;

                throw new SuspiciousOperationException(\sprintf('Invalid Host "%s".', $host));
            }

            if (self::$trustedHostsLiterals || self::$trustedHostsRegexps) {
                // to avoid host header injection attacks, you should provide a list of trusted host patterns

                if (self::hasDeprecatedTrustedHosts()) {
                    trigger_deprecation('symfony/http-foundation', '8.2', 'Populating the "%s::$trustedHosts" property is deprecated; it has no effect anymore.', self::class);
                }

                if (isset(self::$trustedHostsLiterals[$host])) {
                    return $host;
                }

                foreach (self::$trustedHostsRegexps as $regexp) {
                    if (preg_match($regexp, $host)) {
                        return $host;
                    }
                }

                if (!$this->isHostValid) {
                    return '';
                }
                $this->isHostValid = false;

                throw new SuspiciousOperationException(\sprintf('Untrusted Host "%s".', $host));
            }

            return $host;
        }
    }

    class_alias(__NAMESPACE__.'\NativeRequestNetworkMethods', RequestNetworkMethods::class);
}

// Without the extension, these methods are called too often to look for it each time.
// OPcache cannot resolve the constants of the class in a trait, so their values are written here.
if (!trait_exists(RequestNetworkMethods::class, false)) {
    /** @internal */
    trait RequestNetworkMethods
    {
        /**
         * Indicates whether this request originated from a trusted proxy.
         *
         * This can be useful to determine whether or not to trust the
         * contents of a proxy-specific header.
         */
        public function isFromTrustedProxy(): bool
        {
            // same condition as in getSubRequestTrustedHeaderSet(), without the call since this method is called many times per request
            if ('127.0.0.1' === $this->server->get('REMOTE_ADDR') && $this->server->has('SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET')) {
                $this->server->get('SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET');

                return true;
            }

            return self::$trustedProxies && IpUtils::checkIp($this->server->get('REMOTE_ADDR', ''), self::$trustedProxies);
        }

        /**
         * Checks whether the request is secure or not.
         *
         * This method can read the client protocol from the "X-Forwarded-Proto" header
         * when trusted proxies were set via "setTrustedProxies()".
         *
         * The "X-Forwarded-Proto" header must contain the protocol: "https" or "http".
         */
        public function isSecure(): bool
        {
            if ($this->isFromTrustedProxy() && $proto = $this->getTrustedValues(self::HEADER_X_FORWARDED_PROTO)) {
                return \in_array(strtolower($proto[0]), ['https', 'on', 'ssl', '1'], true);
            }

            $https = $this->server->get('HTTPS');

            return $https && (!\is_string($https) || 'off' !== strtolower($https));
        }

        /**
         * Returns the host name.
         *
         * This method can read the client host name from the "X-Forwarded-Host" header
         * when trusted proxies were set via "setTrustedProxies()".
         *
         * The "X-Forwarded-Host" header must contain the client host name.
         *
         * @throws SuspiciousOperationException when the host name is invalid or not trusted
         */
        public function getHost(): string
        {
            if ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
                $host = $host[0];
            } else {
                $host = $this->headers->get('HOST') ?: $this->server->get('SERVER_NAME') ?: $this->server->get('SERVER_ADDR', '');
            }

            // trim and remove port number from host
            // host is lowercase as per RFC 952/2181
            $host = strtolower(preg_replace('/:\d+$/', '', trim($host)));

            // the host can come from the user (HTTP_HOST and depending on the configuration, SERVER_NAME too can come from the user)
            if ($host && !self::isHostValid($host)) {
                if (!$this->isHostValid) {
                    return '';
                }
                $this->isHostValid = false;

                throw new SuspiciousOperationException(\sprintf('Invalid Host "%s".', $host));
            }

            if (self::$trustedHostsLiterals || self::$trustedHostsRegexps) {
                // to avoid host header injection attacks, you should provide a list of trusted host patterns

                if (self::hasDeprecatedTrustedHosts()) {
                    trigger_deprecation('symfony/http-foundation', '8.2', 'Populating the "%s::$trustedHosts" property is deprecated; it has no effect anymore.', self::class);
                }

                if (isset(self::$trustedHostsLiterals[$host])) {
                    return $host;
                }

                foreach (self::$trustedHostsRegexps as $regexp) {
                    if (preg_match($regexp, $host)) {
                        return $host;
                    }
                }

                if (!$this->isHostValid) {
                    return '';
                }
                $this->isHostValid = false;

                throw new SuspiciousOperationException(\sprintf('Untrusted Host "%s".', $host));
            }

            return $host;
        }
    }
}
