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

if (!trait_exists(RequestSessionMethods::class, false)) {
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
            return $this->readSessionScoped();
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
            return $this->readSessionPresenceScoped($skipIfUninitialized);
        }
    }
}
