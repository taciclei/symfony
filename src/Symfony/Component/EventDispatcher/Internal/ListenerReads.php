<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\EventDispatcher\Internal;

if (!trait_exists(ListenerReads::class, false)) {
    /** @internal */
    trait ListenerReads
    {
        public function getListeners(?string $eventName = null): array
        {
            if (null !== $eventName) {
                if (empty($this->listeners[$eventName])) {
                    return [];
                }

                if (isset($this->sorted[$eventName])) {
                    return $this->sorted[$eventName];
                }
            }

            return $this->getListenersScoped($eventName);
        }

        public function hasListeners(?string $eventName = null): bool
        {
            if (null !== $eventName) {
                if (empty($this->listeners[$eventName])) {
                    return false;
                }

                if (!isset($this->removedListeners[$eventName])) {
                    return true;
                }
            }

            return $this->hasListenersScoped($eventName);
        }
    }
}
