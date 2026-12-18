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

use function symfony_rust_response_test as testResponse;

// A preloader may include this file after the extension or PHP supplied
// the trait. Keep the declaration conditional even when OPcache is active.
if (!trait_exists(ResponseStatus::class, false)) {
    /** @internal */
    trait ResponseStatus
    {
        /**
         * Is response invalid?
         *
         * @see https://www.w3.org/Protocols/rfc2616/rfc2616-sec10.html
         *
         * @final
         */
        public function isInvalid(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return $this->statusCode < 100 || $this->statusCode >= 600;
        }

        /**
         * Is response informative?
         *
         * @final
         */
        public function isInformational(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return $this->statusCode >= 100 && $this->statusCode < 200;
        }

        /**
         * Is response successful?
         *
         * @final
         */
        public function isSuccessful(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return $this->statusCode >= 200 && $this->statusCode < 300;
        }

        /**
         * Is the response a redirect?
         *
         * @final
         */
        public function isRedirection(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return $this->statusCode >= 300 && $this->statusCode < 400;
        }

        /**
         * Is there a client error?
         *
         * @final
         */
        public function isClientError(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return $this->statusCode >= 400 && $this->statusCode < 500;
        }

        /**
         * Was there a server side error?
         *
         * @final
         */
        public function isServerError(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return $this->statusCode >= 500 && $this->statusCode < 600;
        }

        /**
         * Is the response OK?
         *
         * @final
         */
        public function isOk(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return 200 === $this->statusCode;
        }

        /**
         * Is the response forbidden?
         *
         * @final
         */
        public function isForbidden(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return 403 === $this->statusCode;
        }

        /**
         * Is the response a not found error?
         *
         * @final
         */
        public function isNotFound(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return 404 === $this->statusCode;
        }

        /**
         * Is the response empty?
         *
         * @final
         */
        public function isEmpty(): bool
        {
            if (\extension_loaded('symfony_rust')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return \in_array($this->statusCode, [204, 304], true);
        }
    }
}
