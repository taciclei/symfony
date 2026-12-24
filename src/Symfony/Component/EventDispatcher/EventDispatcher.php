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

use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\Debug\WrappedListener;
use Symfony\Component\EventDispatcher\Internal\DispatchMethods;
use Symfony\Component\EventDispatcher\Internal\ListenerPriority;
use Symfony\Component\EventDispatcher\Internal\ListenerReads;

use function symfony_rust_dispatch_cached as dispatchCached;

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(ListenerPriority::class, false)) {
    require_once __DIR__.'/Internal/ListenerPriority.php';
}

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(DispatchMethods::class, false)) {
    require_once __DIR__.'/Internal/DispatchMethods.php';
}

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(ListenerReads::class, false)) {
    require_once __DIR__.'/Internal/ListenerReads.php';
}

/**
 * The EventDispatcherInterface is the central point of Symfony's event listener system.
 *
 * Listeners are registered on the manager and events are dispatched through the
 * manager.
 *
 * @author Guilherme Blanco <guilhermeblanco@hotmail.com>
 * @author Jonathan Wage <jonwage@gmail.com>
 * @author Roman Borschel <roman@code-factory.org>
 * @author Bernhard Schussek <bschussek@gmail.com>
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Jordi Boggiano <j.boggiano@seld.be>
 * @author Jordan Alliot <jordan.alliot@gmail.com>
 * @author Nicolas Grekas <p@tchwork.com>
 */
class EventDispatcher implements EventDispatcherInterface
{
    use DispatchMethods;
    use ListenerPriority;
    use ListenerReads;

    private array $listeners = [];
    private array $sorted = [];
    private array $optimized;
    /** @var array<string, \WeakMap<object, array<string, bool>>> */
    private array $removedListeners = [];

    public function __construct()
    {
        if (__CLASS__ === static::class) {
            $this->optimized = [];
        }
    }

    public function dispatch(object $event, ?string $eventName = null): object
    {
        if (\defined('SYMFONY_RUST_ABI_1') && dispatchCached($this, $event, $eventName)) {
            return $event;
        }

        // Keep the userland call frame across listener exceptions under the tracing JIT.
        return $this->dispatchNative($event, $eventName);
    }

    /**
     * @template T of object
     *
     * @param T $event
     *
     * @return T
     */
    private function dispatchScoped(object $event, ?string $eventName = null): object
    {
        $eventName ??= $event::class;

        if (\defined('SYMFONY_RUST_ABI_1')) {
            // A listener may clone the dispatcher. Never keep property references across its call.
            return symfony_rust_dispatch([$this->listeners], isset($this->optimized) ? [$this->optimized] : [], $this, $event, $eventName, $this->optimizeListeners(...), $this->callListeners(...));
        }

        if (isset($this->optimized)) {
            $listeners = $this->optimized[$eventName] ?? (empty($this->listeners[$eventName]) ? [] : $this->optimizeListeners($eventName));
        } else {
            $listeners = $this->getListeners($eventName);
        }

        if ($listeners) {
            $this->callListeners($listeners, $eventName, $event);
        }

        return $event;
    }

    private function getListenersScoped(?string $eventName = null): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_get_listeners([&$this->listeners, &$this->sorted, &$this->removedListeners], $eventName);
        }

        if (null !== $eventName) {
            if (empty($this->listeners[$eventName])) {
                return [];
            }

            if (!isset($this->sorted[$eventName])) {
                $this->sortListeners($eventName);
            }

            return $this->sorted[$eventName];
        }

        foreach ($this->listeners as $eventName => $eventListeners) {
            if (!isset($this->sorted[$eventName])) {
                $this->sortListeners($eventName);
            }
        }

        return array_filter($this->sorted);
    }

    public function getListenerPriority(string $eventName, callable|array $listener): ?int
    {
        return $this->priorityNative($eventName, $listener);
    }

    private function priorityScoped(string $eventName, mixed $listener): ?int
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_get_listener_priority([&$this->listeners, &$this->sorted, &$this->removedListeners], $eventName, $listener);
        }

        if (empty($this->listeners[$eventName])) {
            return null;
        }

        if (isset($this->removedListeners[$eventName])) {
            $this->sortListeners($eventName);
        }

        if (\is_array($listener) && isset($listener[0]) && $listener[0] instanceof \Closure && 2 >= \count($listener)) {
            $listener[0] = $listener[0]();
            $listener[1] ??= '__invoke';
        }

        foreach ($this->listeners[$eventName] as $priority => &$listeners) {
            foreach ($listeners as &$v) {
                // Lazy listeners are arrays, they can never match a non-array listener
                if (\is_array($listener) && $v !== $listener && \is_array($v) && isset($v[0]) && $v[0] instanceof \Closure && 2 >= \count($v)) {
                    $v[0] = $v[0]();
                    $v[1] ??= '__invoke';
                }
                if ($v === $listener || ($listener instanceof \Closure && $v == $listener)) {
                    return $priority;
                }
            }
        }

        return null;
    }

    private function hasListenersScoped(?string $eventName = null): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_has_listeners([&$this->listeners, &$this->sorted, &$this->removedListeners], $eventName, $this);
        }

        if (null !== $eventName) {
            if (empty($this->listeners[$eventName])) {
                return false;
            }

            if (isset($this->removedListeners[$eventName])) {
                $this->sortListeners($eventName);
            }

            return !empty($this->listeners[$eventName]);
        }

        foreach (array_keys($this->listeners) as $eventName) {
            if ($this->hasListeners($eventName)) {
                return true;
            }
        }

        return false;
    }

    public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_add_listener($this->listeners, $eventName, $listener, $priority);
        } else {
            $this->listeners[$eventName][$priority][] = $listener;
        }

        unset($this->sorted[$eventName], $this->optimized[$eventName]);
    }

    public function removeListener(string $eventName, callable|array $listener): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_remove_listener([&$this->listeners, &$this->sorted, &$this->removedListeners], $eventName, $listener, function () use ($eventName): void {
                unset($this->sorted[$eventName], $this->optimized[$eventName]);
            });

            return;
        }

        if (empty($this->listeners[$eventName])) {
            return;
        }

        if (($isArray = \is_array($listener) && isset($listener[0]) && 2 >= \count($listener)) && $listener[0] instanceof \Closure) {
            $listener[0] = $listener[0]();
            $listener[1] ??= '__invoke';
        }

        $lazy = false;

        foreach ($this->listeners[$eventName] as $priority => &$listeners) {
            foreach ($listeners as $k => &$v) {
                if (\is_array($v) && isset($v[0]) && $v[0] instanceof \Closure && 2 >= \count($v)) {
                    // Comparing would require initializing the listener, defer instead
                    $lazy = true;
                    continue;
                }
                if ($v === $listener || ($listener instanceof \Closure && $v == $listener)) {
                    unset($listeners[$k], $this->sorted[$eventName], $this->optimized[$eventName]);
                }
            }

            if (!$listeners) {
                unset($this->listeners[$eventName][$priority]);
            }
        }

        if ($lazy && $isArray && \is_object($listener[0])) {
            // The listener might be one of the services that are not initialized yet.
            // Defer the removal to the moment they are instantiated anyway.
            $removedListeners = $this->removedListeners[$eventName] ??= new \WeakMap();
            $methods = $removedListeners[$listener[0]] ?? [];
            $methods[\is_string($listener[1] ?? null) ? $listener[1] : '__invoke'] = true;
            $removedListeners[$listener[0]] = $methods;
        }
    }

    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_add_subscriber($this, $subscriber, self::getDefaultPriority(...), static function ($listeners) {
                foreach ($listeners as $listener) {
                    yield $listener;
                }
            });

            return;
        }

        foreach ($subscriber->getSubscribedEvents() as $eventName => $params) {
            if (\is_string($params)) {
                $this->addListener($eventName, [$subscriber, $params]);
            } elseif (isset($params['method'])) {
                $this->addListener($eventName, [$subscriber, $params['method']], $params['priority'] ?? self::getDefaultPriority($subscriber, $eventName, $params));
            } elseif (\is_string($params[0])) {
                $this->addListener($eventName, [$subscriber, $params[0]], $params[1] ?? 0);
            } else {
                foreach ($params as $listener) {
                    $this->addListener($eventName, [$subscriber, $listener['method'] ?? $listener[0]], $listener['priority'] ?? $listener[1] ?? self::getDefaultPriority($subscriber, $eventName, $listener));
                }
            }
        }
    }

    public function removeSubscriber(EventSubscriberInterface $subscriber): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_remove_subscriber($this, $subscriber);

            return;
        }

        foreach ($subscriber->getSubscribedEvents() as $eventName => $params) {
            if (\is_array($params) && !isset($params['method']) && \is_array($params[0])) {
                foreach ($params as $listener) {
                    $this->removeListener($eventName, [$subscriber, $listener['method'] ?? $listener[0]]);
                }
            } else {
                $this->removeListener($eventName, [$subscriber, \is_string($params) ? $params : ($params['method'] ?? $params[0])]);
            }
        }
    }

    /**
     * Triggers the listeners of an event.
     *
     * This method can be overridden to add functionality that is executed
     * for each listener.
     *
     * @param callable[] $listeners The event listeners
     * @param string     $eventName The name of the event to dispatch
     * @param object     $event     The event object to pass to the event handlers/listeners
     */
    protected function callListeners(iterable $listeners, string $eventName, object $event): void
    {
        $stoppable = $event instanceof StoppableEventInterface;

        // A subclass can supply arbitrary iterables. PHP must invoke these
        // listeners in this scope to preserve visibility and callable errors.
        if (\defined('SYMFONY_RUST_ABI_1') && self::class === static::class) {
            symfony_rust_call_listeners($listeners, [&$event, &$eventName, $this], $stoppable);

            return;
        }

        foreach ($listeners as $listener) {
            if ($stoppable && $event->isPropagationStopped()) {
                break;
            }
            $listener($event, $eventName, $this);
        }
    }

    /**
     * Sorts the internal list of listeners for the given event by priority.
     */
    /**
     * Rejects "before"/"after" keys when no priority is declared, since the dispatcher would otherwise ignore them and use 0.
     */
    private static function getDefaultPriority(EventSubscriberInterface $subscriber, string $eventName, array $params): int
    {
        if (\defined('SYMFONY_RUST_ABI_1') ? symfony_rust_subscriber_has_constraints($params) : ((array) ($params['before'] ?? []) || (array) ($params['after'] ?? []))) {
            throw new \LogicException(\sprintf('The "before"/"after" keys of "%s::getSubscribedEvents()" for event "%s" need a "priority" when the subscriber is added with "addSubscriber()": they only apply to subscribers registered as services.', get_debug_type($subscriber), $eventName));
        }

        return 0;
    }

    private function sortListeners(string $eventName): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_sort_listeners([&$this->listeners, &$this->sorted, &$this->removedListeners], $eventName);

            return;
        }

        $removedListeners = $this->removedListeners[$eventName] ?? null;
        unset($this->removedListeners[$eventName]);

        do {
            krsort($this->listeners[$eventName]);
            // Initializing a lazy listener can add listeners for the same event.
            // That unsets $this->sorted[$eventName], which is the signal to sort again.
            $this->sorted[$eventName] = [];
            $sorted = [];

            foreach ($this->listeners[$eventName] as $priority => &$listeners) {
                foreach ($listeners as $k => &$listener) {
                    if (\is_array($listener) && isset($listener[0]) && $listener[0] instanceof \Closure && 2 >= \count($listener)) {
                        $listener[0] = $listener[0]();
                        $listener[1] ??= '__invoke';

                        if (isset($removedListeners[$listener[0]][$listener[1]])) {
                            unset($listeners[$k]);
                            continue;
                        }
                    }
                    $sorted[] = $listener;
                }

                if (!$listeners) {
                    unset($this->listeners[$eventName][$priority]);
                }
            }
            unset($listeners, $listener);
        } while (!isset($this->sorted[$eventName]));

        $this->sorted[$eventName] = $sorted;
    }

    /**
     * Optimizes the internal list of listeners for the given event by priority.
     */
    private function optimizeListeners(string $eventName): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $toClosure = static fn ($listener) => $listener(...);

            return symfony_rust_optimize_listeners([&$this->listeners, &$this->sorted, &$this->removedListeners, &$this->optimized], $eventName, static function (&$listener, &$closure) use ($toClosure): \Closure {
                return static function (...$args) use (&$listener, &$closure, $toClosure) {
                    symfony_rust_call_lazy_listener([&$listener, &$closure], $args, $toClosure);
                };
            }, $toClosure);
        }

        if (isset($this->removedListeners[$eventName])) {
            $this->sortListeners($eventName);
        }

        krsort($this->listeners[$eventName]);
        $this->optimized[$eventName] = [];

        foreach ($this->listeners[$eventName] as &$listeners) {
            foreach ($listeners as &$listener) {
                if (\is_array($listener) && isset($listener[0]) && $listener[0] instanceof \Closure && 2 >= \count($listener)) {
                    $closure = &$this->optimized[$eventName][];
                    $closure = static function (...$args) use (&$listener, &$closure) {
                        if ($listener[0] instanceof \Closure) {
                            $listener[0] = $listener[0]();
                            $listener[1] ??= '__invoke';
                        }
                        ($closure = $listener(...))(...$args);
                    };
                } else {
                    $this->optimized[$eventName][] = $listener instanceof WrappedListener ? $listener : $listener(...);
                }
            }
        }

        return $this->optimized[$eventName];
    }
}
