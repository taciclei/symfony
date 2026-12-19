<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\ImmutableEventDispatcher;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

final class SpecializedDispatcherBoundaryTest extends TestCase
{
    public function testImmutableDelegatesNullWithoutNormalizingAndUsesTheSelectedBackend()
    {
        $inner = new class extends EventDispatcher {
            public array $calls = [];
            public array $frames = [];

            public function dispatch(object $event, ?string $eventName = null): object
            {
                $this->calls[] = [$eventName, func_num_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }
        };
        self::assertSame($inner, (new ImmutableEventDispatcher($inner))->dispatch(new Event()));
        self::assertSame([[null, 2]], $inner->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_immutable_call', $inner->frames, true));
    }

    public function testImmutableMutationNeverReachesTheWrappedDispatcher()
    {
        $inner = new EventDispatcher();
        $proxy = new ImmutableEventDispatcher($inner);
        try {
            $proxy->addListener('event', static function () {});
            self::fail('Immutable dispatchers must reject mutations.');
        } catch (BadMethodCallException $error) {
            self::assertSame('Unmodifiable event dispatchers must not be modified.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_immutable_call', array_column($error->getTrace(), 'function'), true));
        }
        self::assertFalse($inner->hasListeners());
    }

    public function testImmutableMutationDoesNotReadAnUninitializedDispatcher()
    {
        $dispatcher = (new ReflectionClass(ImmutableEventDispatcher::class))->newInstanceWithoutConstructor();
        $this->expectException(BadMethodCallException::class);
        $dispatcher->removeListener('event', static function () {});
    }

    public function testScopedMergeUsesTheSelectedBackendAndDoesNotRepeatAfterFailure()
    {
        $error = new RuntimeException('lookup failed');
        $inner = new class($error) extends EventDispatcher {
            public int $reads = 0;
            public array $frames = [];

            public function __construct(private Throwable $error)
            {
                parent::__construct();
            }

            public function getListeners(?string $eventName = null): array
            {
                ++$this->reads;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                throw $this->error;
            }
        };
        $scoped = new ScopedEventDispatcher($inner);
        $listener = static function () {};
        try {
            $scoped->addListener('event', $listener);
            self::fail('Lookup must fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        $scoped->addListener('event', $listener);
        self::assertSame(1, $inner->reads);
        self::assertSame([$listener], $scoped->getListeners('event'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_scoped_merge', $inner->frames, true));
    }

    public function testScopedClonesAndNumericNamesKeepTheParentSnapshot()
    {
        $inner = new EventDispatcher();
        $inner->addListener('0', $first = static function () {}, \PHP_INT_MAX);
        $scoped = new ScopedEventDispatcher($inner);
        $scoped->addListener('0', $local = static function () {}, \PHP_INT_MIN);
        $clone = clone $scoped;
        $inner->addListener('0', static function () {});
        $scoped->removeListener('0', $first);
        self::assertSame([$local], $scoped->getListeners('0'));
        self::assertSame([$first, $local], $clone->getListeners('0'));
        self::assertSame([0 => [$local]], $scoped->getListeners());
    }

    public function testScopedMergeKeepsReentrantLocalRegistration()
    {
        $inner = new class extends EventDispatcher {
            public ?ScopedEventDispatcher $scoped = null;
            public mixed $local;

            public function getListeners(?string $eventName = null): array
            {
                $this->scoped->addListener($eventName, $this->local);

                return parent::getListeners($eventName);
            }
        };
        $inner->addListener('event', $parent = static function () {});
        $inner->local = $local = static function () {};
        $scoped = $inner->scoped = new ScopedEventDispatcher($inner);
        $scoped->addListener('event', $last = static function () {});
        self::assertSame([$local, $parent, $last], $scoped->getListeners('event'));
    }

    public function testCompiledLocatorAndListenersUseTheSelectedBackend()
    {
        $frames = [];
        $service = new class($frames) {
            public function __construct(public array &$frames)
            {
            }

            public function onEvent(): void
            {
                $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            }
        };
        $locator = new BoundaryDispatcherLocator(static fn () => $service);
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], $locator);
        $dispatcher->dispatch(new Event(), 'event');
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(['service'], $locator->fetched);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_compiled_service', $locator->frames[0], true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_compiled_call', $frames[0], true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_compiled_dispatch', $frames[1], true));
    }

    public function testCompiledMapOrderIsNotPriorityOrderAndServicesAreShared()
    {
        $called = [];
        $service = new class($called) {
            public function __construct(public array &$called)
            {
            }

            public function first(): void
            {
                $this->called[] = 'first';
            }

            public function second(): void
            {
                $this->called[] = 'second';
            }
        };
        $locator = new BoundaryDispatcherLocator(static fn () => $service);
        $dispatcher = new CompiledEventDispatcher(['0' => [-5 => [['0', 'first']], 10 => [['0', 'second']]], "b\0\xff" => [0 => [['0', 'second']]]], $locator);
        $dispatcher->dispatch(new Event(), '0');
        $dispatcher->dispatch(new Event(), "b\0\xff");
        self::assertSame(['first', 'second', 'second'], $called);
        self::assertSame(['0'], $locator->fetched);
    }

    public function testCompiledFailedLocatorIsRetriedAndKeepsExceptionIdentity()
    {
        $error = new RuntimeException('unavailable');
        $attempts = 0;
        $locator = new BoundaryDispatcherLocator(static function () use ($error, &$attempts) {
            if (1 === ++$attempts) {
                throw $error;
            }

            return new class {
                public function onEvent(): void
                {
                }
            };
        });
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], $locator);
        try {
            $dispatcher->dispatch(new Event(), 'event');
            self::fail('The first fetch must fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        $dispatcher->dispatch(new Event(), 'event');
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(2, $attempts);
    }

    public function testCompiledShutdownReleasesServicesAndThawedStateImmediately()
    {
        $locator = new BoundaryDispatcherLocator(static fn () => new class {
            public function onEvent(): void
            {
            }
        });
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], $locator);
        $dispatcher->dispatch(new Event(), 'event');
        $listeners = $dispatcher->getListeners('event');
        $reference = WeakReference::create($listeners[0][0]);
        unset($listeners);
        $dispatcher->shutdown();
        self::assertNull($reference->get());
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(['service', 'service'], $locator->fetched);
    }

    public function testCompiledColdAndWarmCallsKeepDifferentReferenceBehavior()
    {
        $service = new class {
            public function onEvent(object &$event, string &$name): void
            {
                $event = new stdClass();
                $name = 'changed';
            }
        };
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], new BoundaryDispatcherLocator(static fn () => $service));
        $event = new Event();
        self::assertSame($event, $dispatcher->dispatch($event, 'event'));
        self::assertInstanceOf(stdClass::class, $dispatcher->dispatch($event, 'event'));
    }

    public function testCompiledStoppedEventsNeverResolveServices()
    {
        $locator = new BoundaryDispatcherLocator(static fn () => new stdClass());
        $dispatcher = new CompiledEventDispatcher([Event::class => [0 => [['service', 'missing']]]], $locator);
        $event = new Event();
        $event->stopPropagation();
        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertTrue($dispatcher->hasListeners());
        self::assertSame([], $locator->fetched);
    }

    public function testCompiledNullAndEmptyGroupsDoNotResolveServices()
    {
        $locator = new BoundaryDispatcherLocator(static fn () => new stdClass());
        $dispatcher = new CompiledEventDispatcher(['null' => null, 'empty' => []], $locator);
        self::assertTrue($dispatcher->hasListeners());
        self::assertFalse($dispatcher->hasListeners('null'));
        self::assertFalse($dispatcher->hasListeners('empty'));
        $event = new Event();
        self::assertSame($event, $dispatcher->dispatch($event, 'null'));
        self::assertSame($event, $dispatcher->dispatch($event, 'empty'));
        self::assertSame([], $locator->fetched);
    }

    public function testCompiledRecursiveDispatchUsesTheResolvedCallable()
    {
        $calls = 0;
        $service = new class($calls) {
            public function __construct(private int &$calls)
            {
            }

            public function onEvent(object $event, string $name, CompiledEventDispatcher $dispatcher): void
            {
                if (1 === ++$this->calls) {
                    $dispatcher->dispatch($event, $name);
                }
            }
        };
        $locator = new BoundaryDispatcherLocator(static fn () => $service);
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], $locator);
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(2, $calls);
        self::assertSame(['service'], $locator->fetched);
    }

    public function testCompiledInvalidMethodKeepsTheResolvedServiceForRetry()
    {
        $locator = new BoundaryDispatcherLocator(static fn () => new stdClass());
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'missing']]]], $locator);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $dispatcher->dispatch(new Event(), 'event');
                self::fail('The missing method must fail.');
            } catch (Error $error) {
                self::assertStringContainsString('stdClass::missing()', $error->getMessage());
            }
        }
        self::assertSame(['service'], $locator->fetched);
    }

    public function testScopedEmptyInheritedGroupsKeepTheirOriginalTruthiness()
    {
        $inner = new class extends EventDispatcher {
            public function getListeners(?string $eventName = null): array
            {
                return null === $eventName ? ['other' => []] : [];
            }

            public function hasListeners(?string $eventName = null): bool
            {
                return false;
            }
        };
        $scoped = new ScopedEventDispatcher($inner);
        self::assertFalse($scoped->hasListeners());
        $scoped->removeListener('local', static function () {});
        self::assertTrue($scoped->hasListeners());
        self::assertSame(['other' => []], $scoped->getListeners());
    }

    public function testCompiledListenerCyclesRemainVisibleToTheGarbageCollector()
    {
        $dispatcher = null;
        $locator = new BoundaryDispatcherLocator(static fn () => new class {
            public function onEvent(): void
            {
            }
        });
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], $locator);
        $event = new Event();
        $event->stopPropagation();
        $dispatcher->dispatch($event, 'event');
        $reference = WeakReference::create($dispatcher);
        unset($dispatcher);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testCompiledShutdownDuringFetchRebuildsOnlyTheReachedSlot()
    {
        $dispatcher = null;
        $calls = 0;
        $service = new class($calls) {
            public function __construct(private int &$calls)
            {
            }

            public function onEvent(): void
            {
                ++$this->calls;
            }
        };
        $locator = new BoundaryDispatcherLocator(static function () use (&$dispatcher, $service) {
            $dispatcher->shutdown();

            return $service;
        });
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['service', 'onEvent']]]], $locator);
        $dispatcher->dispatch(new Event(), 'event');
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(2, $calls);
        self::assertSame(['service'], $locator->fetched);
    }
}

final class BoundaryDispatcherLocator implements ContainerInterface
{
    public array $fetched = [];
    public array $frames = [];

    public function __construct(private Closure $factory)
    {
    }

    public function get(string $id): mixed
    {
        $this->fetched[] = $id;
        $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

        return ($this->factory)($id);
    }

    public function has(string $id): bool
    {
        return true;
    }
}
