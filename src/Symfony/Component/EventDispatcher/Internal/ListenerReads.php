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
            return $this->getListenersScoped($eventName);
        }

        public function hasListeners(?string $eventName = null): bool
        {
            return $this->hasListenersScoped($eventName);
        }
    }
}
