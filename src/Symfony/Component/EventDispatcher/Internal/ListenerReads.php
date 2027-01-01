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

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(ListenerReads::class, false)) {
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
