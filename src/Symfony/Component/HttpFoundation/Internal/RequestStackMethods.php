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

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function symfony_rust_stack_get_session as readStackSession;
use function symfony_rust_stack_head as firstStackRequest;
use function symfony_rust_stack_lookup as lookupStackRequest;
use function symfony_rust_stack_pop as popStackRequest;
use function symfony_rust_stack_read as readStackRequest;

// A preloader may include this file after the extension or PHP supplied
// the trait. Keep the declaration conditional even when OPcache is active.
// The extension supplies this trait, except for the classes that OPcache preloads.
if (\defined('SYMFONY_RUST_ABI_1') && !trait_exists(RequestStackMethods::class, false)) {
    /** @internal */
    trait PreloadedRequestStackMethods
    {
        /**
         * Pops the current request from the stack.
         *
         * This operation lets the current request go out of scope.
         *
         * This method should generally not be called directly as the stack
         * management should be taken care of by the application itself.
         */
        public function pop(): ?Request
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (\function_exists('symfony_rust_stack_read')) {
                    return readStackRequest();
                }

                if (false !== $request = popStackRequest($this)) {
                    return $request;
                }
            }

            return $this->readStack(-1);
        }

        public function getCurrentRequest(): ?Request
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (\function_exists('symfony_rust_stack_read')) {
                    return readStackRequest();
                }

                if (self::class === static::class) {
                    return lookupStackRequest($this->requests, 1);
                }

                return $this->readStack(1);
            }

            return $this->requests[\count($this->requests) - 1] ?? null;
        }

        /**
         * Gets the main request.
         *
         * Be warned that making your code aware of the main request
         * might make it un-compatible with other features of your framework
         * like ESI support.
         */
        public function getMainRequest(): ?Request
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (\function_exists('symfony_rust_stack_read')) {
                    return readStackRequest();
                }

                if (self::class === static::class) {
                    return firstStackRequest($this->requests);
                }

                return $this->readStack(0);
            }

            if (!$this->requests) {
                return null;
            }

            return $this->requests[0];
        }

        /**
         * Returns the parent request of the current.
         *
         * Be warned that making your code aware of the parent request
         * might make it un-compatible with other features of your framework
         * like ESI support.
         *
         * If current Request is the main request, it returns null.
         */
        public function getParentRequest(): ?Request
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (\function_exists('symfony_rust_stack_read')) {
                    return readStackRequest();
                }

                if (self::class === static::class) {
                    return lookupStackRequest($this->requests, 2);
                }

                return $this->readStack(2);
            }

            $pos = \count($this->requests) - 2;

            return $this->requests[$pos] ?? null;
        }

        /**
         * Gets the current session.
         *
         * @throws SessionNotFoundException
         */
        public function getSession(): SessionInterface
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (!\function_exists('symfony_rust_stack_get_session')) {
                    return $this->readStackSession();
                }
                if (null !== $session = readStackSession()) {
                    return $session;
                }
            } else {
                $request = $this->requests[\count($this->requests) - 1] ?? null;
                if (null !== $request && $request->hasSession()) {
                    return $request->getSession();
                }
            }

            throw new SessionNotFoundException();
        }
    }

    class_alias(__NAMESPACE__.'\PreloadedRequestStackMethods', RequestStackMethods::class);
}

// Without the extension, these methods are called too often to look for it each time.
if (!trait_exists(RequestStackMethods::class, false)) {
    /** @internal */
    trait RequestStackMethods
    {
        /**
         * Pops the current request from the stack.
         *
         * This operation lets the current request go out of scope.
         *
         * This method should generally not be called directly as the stack
         * management should be taken care of by the application itself.
         */
        public function pop(): ?Request
        {
            return $this->readStack(-1);
        }

        public function getCurrentRequest(): ?Request
        {
            return $this->requests[\count($this->requests) - 1] ?? null;
        }

        /**
         * Gets the main request.
         *
         * Be warned that making your code aware of the main request
         * might make it un-compatible with other features of your framework
         * like ESI support.
         */
        public function getMainRequest(): ?Request
        {
            if (!$this->requests) {
                return null;
            }

            return $this->requests[0];
        }

        /**
         * Returns the parent request of the current.
         *
         * Be warned that making your code aware of the parent request
         * might make it un-compatible with other features of your framework
         * like ESI support.
         *
         * If current Request is the main request, it returns null.
         */
        public function getParentRequest(): ?Request
        {
            $pos = \count($this->requests) - 2;

            return $this->requests[$pos] ?? null;
        }

        /**
         * Gets the current session.
         *
         * @throws SessionNotFoundException
         */
        public function getSession(): SessionInterface
        {
            $request = $this->requests[\count($this->requests) - 1] ?? null;
            if (null !== $request && $request->hasSession()) {
                return $request->getSession();
            }

            throw new SessionNotFoundException();
        }
    }
}
