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

use Symfony\Component\HttpFoundation\JsonResponse;

use function symfony_rust_response_reason as responseReason;
use function symfony_rust_response_test as testResponse;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

// A preloader may include this file after the extension or PHP supplied
// the trait. Keep the declaration conditional even when OPcache is active.
if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(ResponseStatus::class, false)) {
    /** @internal */
    trait ResponseStatus
    {
        /**
         * Sets the response status code.
         *
         * If the status text is null it will be automatically populated for the known
         * status codes and left empty otherwise.
         *
         * @return $this
         *
         * @throws \InvalidArgumentException When the HTTP status code is not valid
         *
         * @final
         */
        public function setStatusCode(int $code, ?string $text = null): static
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if ((self::class === $this::class || JsonResponse::class === $this::class) && null !== $reason = responseReason($code, $text, self::$statusTexts)) {
                    $this->statusCode = $code;
                    $this->statusText = $reason;

                    return $this;
                }

                return $this->writeStatusCodeScoped($code, $text);
            }

            $this->statusCode = $code;
            if ($this->isInvalid()) {
                throw new \InvalidArgumentException(\sprintf('The HTTP status code "%s" is not valid.', $code));
            }

            $this->statusText = $text ?? self::$statusTexts[$code] ?? 'unknown status';

            return $this;
        }

        /**
         * Retrieves the status code for the current web response.
         *
         * @final
         */
        public function getStatusCode(): int
        {
            return $this->readStatusCodeScoped();
        }

        /**
         * Is response invalid?
         *
         * @see https://www.w3.org/Protocols/rfc2616/rfc2616-sec10.html
         *
         * @final
         */
        public function isInvalid(): bool
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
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
            if (\defined('SYMFONY_RUST_ABI_1')) {
                $matches = testResponse($this, __FUNCTION__);

                return $matches ?? $this->matchesStatus(__FUNCTION__);
            }

            return \in_array($this->statusCode, [204, 304], true);
        }
    }
}
