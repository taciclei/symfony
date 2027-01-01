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

// Without the extension, one file declares these traits: looking for each of
// them, or for the extension in each method, costs more than their own code.
if (!\defined('SYMFONY_RUST_ABI_1') && !trait_exists(ArgumentReads::class, false)) {
    /** @internal */
    trait ArgumentReads
    {
        /**
         * Get argument by key.
         *
         * @throws \InvalidArgumentException if key is not found
         */
        public function getArgument(string $key): mixed
        {
            if ($this->hasArgument($key)) {
                return $this->arguments[$key];
            }

            throw new \InvalidArgumentException(\sprintf('Argument "%s" not found.', $key));
        }

        /**
         * Has argument.
         */
        public function hasArgument(string $key): bool
        {
            return \array_key_exists($key, $this->arguments);
        }
    }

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

    /** @internal */
    trait ListenerPriority
    {
        private function priorityNative(string $eventName, mixed $listener): ?int
        {
            return $this->priorityScoped($eventName, $listener);
        }
    }

    /** @internal */
    trait ListenerReads
    {
        public function getListeners(?string $eventName = null): array
        {
            if (null !== $eventName) {
                if (empty($this->listeners[$eventName])) {
                    return [];
                }

                if (!isset($this->sorted[$eventName])) {
                    $this->sortListeners($eventName);
                }

                return $this->sorted[$eventName];
            }

            return $this->getListenersScoped();
        }

        public function hasListeners(?string $eventName = null): bool
        {
            if (null !== $eventName) {
                if (empty($this->listeners[$eventName])) {
                    return false;
                }

                if (isset($this->removedListeners[$eventName])) {
                    $this->sortListeners($eventName);
                }

                return !empty($this->listeners[$eventName]);
            }

            return $this->hasListenersScoped();
        }
    }
} elseif (!\defined('SYMFONY_RUST_ABI_1') && !\defined('SYMFONY_RUST_TRAITS_0')) {
    // An extension that is older than its constant supplies most of the traits.
    // The other files of this directory then declare the missing ones.
    \define('SYMFONY_RUST_TRAITS_0', true);
}
