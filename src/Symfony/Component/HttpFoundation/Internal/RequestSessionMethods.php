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
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function symfony_rust_session_get as readRequestSession;
use function symfony_rust_session_has as hasRequestSession;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(RequestSessionMethods::class, false)) {
    /** @internal */
    trait RequestSessionMethods
    {
        /**
         * Gets the Session.
         *
         * @throws SessionNotFoundException When session is not set properly
         */
        public function getSession(): SessionInterface
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (!\function_exists('symfony_rust_session_get')) {
                    return $this->readSessionScoped();
                }
                $session = readRequestSession();
            } else {
                $session = $this->session;
                if (!$session instanceof SessionInterface && null !== $session) {
                    $this->setSession($session = $session());
                }
            }

            if (null === $session) {
                throw new SessionNotFoundException('Session has not been set.');
            }

            return $session;
        }

        /**
         * Whether the request contains a Session object.
         *
         * This method does not give any information about the state of the session object,
         * like whether the session is started or not. It is just a way to check if this Request
         * is associated with a Session instance.
         *
         * @param bool $skipIfUninitialized When true, ignores factories injected by `setSessionFactory`
         */
        public function hasSession(bool $skipIfUninitialized = false): bool
        {
            if (\defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_session_has')) {
                return hasRequestSession();
            }

            if (\defined('SYMFONY_RUST_ABI_1')) {
                return $this->readSessionPresenceScoped($skipIfUninitialized);
            }

            return null !== $this->session && (!$skipIfUninitialized || $this->session instanceof SessionInterface);
        }
    }
}
