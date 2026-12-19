<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\EventDispatcher;

/**
 * A read-only proxy for an event dispatcher.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class ImmutableEventDispatcher implements EventDispatcherInterface
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    public function dispatch(object $event, ?string $eventName = null): object
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_immutable_call($this->dispatcher, 'dispatch', [$event, $eventName]);
        }

        return $this->dispatcher->dispatch($event, $eventName);
    }

    public function addListener(string $eventName, callable|array $listener, int $priority = 0): never
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_immutable_call(null, 'addListener', []);
        }

        throw new \BadMethodCallException('Unmodifiable event dispatchers must not be modified.');
    }

    public function addSubscriber(EventSubscriberInterface $subscriber): never
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_immutable_call(null, 'addSubscriber', []);
        }

        throw new \BadMethodCallException('Unmodifiable event dispatchers must not be modified.');
    }

    public function removeListener(string $eventName, callable|array $listener): never
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_immutable_call(null, 'removeListener', []);
        }

        throw new \BadMethodCallException('Unmodifiable event dispatchers must not be modified.');
    }

    public function removeSubscriber(EventSubscriberInterface $subscriber): never
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_immutable_call(null, 'removeSubscriber', []);
        }

        throw new \BadMethodCallException('Unmodifiable event dispatchers must not be modified.');
    }

    public function getListeners(?string $eventName = null): array
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_immutable_call($this->dispatcher, 'getListeners', [$eventName]);
        }

        return $this->dispatcher->getListeners($eventName);
    }

    public function getListenerPriority(string $eventName, callable|array $listener): ?int
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_immutable_call($this->dispatcher, 'getListenerPriority', [$eventName, $listener]);
        }

        return $this->dispatcher->getListenerPriority($eventName, $listener);
    }

    public function hasListeners(?string $eventName = null): bool
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_immutable_call($this->dispatcher, 'hasListeners', [$eventName]);
        }

        return $this->dispatcher->hasListeners($eventName);
    }
}
