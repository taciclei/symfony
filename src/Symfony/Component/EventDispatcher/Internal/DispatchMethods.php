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

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(DispatchMethods::class, false)) {
    /** @internal */
    trait DispatchMethods
    {
        /**
         * @template T of object
         *
         * @param T $event
         *
         * @return T
         */
        private function dispatchNative(object $event, ?string $eventName): object
        {
            return $this->dispatchScoped($event, $eventName);
        }
    }
}
