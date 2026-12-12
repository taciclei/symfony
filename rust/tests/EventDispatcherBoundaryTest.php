<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

final class EventDispatcherBoundaryTest extends TestCase
{
    #[DataProvider('eventNames')]
    public function testPreservesEventNameBytes(string $name)
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $received = null;
        $dispatcher->addListener($name, static function (...$arguments) use (&$received) { $received = $arguments; });

        self::assertSame($event, $dispatcher->dispatch($event, $name));
        self::assertSame([$event, $name, $dispatcher], $received);
    }

    public static function eventNames(): iterable
    {
        yield [''];
        yield ["binary\xff\0name"];
        yield ['événement'];
        foreach (['0', '-0', '01', '-1', '+1', ' 1', '1.0', '1e2', (string) \PHP_INT_MIN, (string) \PHP_INT_MAX, '9223372036854775808', '-9223372036854775809'] as $name) {
            yield [$name];
        }
    }

    #[DataProvider('eventNames')]
    public function testRegistrationUsesPhpArrayKeys(string $name)
    {
        $dispatcher = new EventDispatcher();
        $listener = static function () {};
        $dispatcher->addListener($name, $listener);

        self::assertSame([$name => [$listener]], $dispatcher->getListeners());
    }

    public function testRegistrationKeepsDuplicateListenersAndPriorityOrder()
    {
        $dispatcher = new EventDispatcher();
        $first = static function () {};
        $second = static function () {};
        $high = static function () {};
        $low = static function () {};
        $dispatcher->addListener('event', $first);
        $dispatcher->addListener('event', $low, \PHP_INT_MIN);
        $dispatcher->addListener('event', $second);
        $dispatcher->addListener('event', $high, \PHP_INT_MAX);
        $dispatcher->addListener('event', $first);

        self::assertSame([$high, $first, $second, $first, $low], $dispatcher->getListeners('event'));
    }

    public function testRegistrationInvalidatesBothListenerCaches()
    {
        $dispatcher = new EventDispatcher();
        $trace = [];
        $first = static function () use (&$trace) { $trace[] = 'first'; };
        $second = static function () use (&$trace) { $trace[] = 'second'; };
        $dispatcher->addListener('event', $first);
        $dispatcher->getListeners('event');
        $dispatcher->dispatch(new stdClass(), 'event');
        $dispatcher->addListener('event', $second, 1);

        self::assertSame([$second, $first], $dispatcher->getListeners('event'));
        $dispatcher->dispatch(new stdClass(), 'event');
        self::assertSame(['first', 'second', 'first'], $trace);
    }

    public function testRegistrationSeparatesClonedListenerArrays()
    {
        $dispatcher = new EventDispatcher();
        $first = static function () {};
        $second = static function () {};
        $third = static function () {};
        $dispatcher->addListener('event', $first);
        $clone = clone $dispatcher;
        $clone->addListener('event', $second);
        $clone->addListener('event', $third, 1);
        $clone->addListener('other', $second);

        self::assertSame(['event' => [$first]], $dispatcher->getListeners());
        self::assertSame(['event' => [$third, $first, $second], 'other' => [$second]], $clone->getListeners());
    }

    public function testRegistrationCopiesCallableArraysButPreservesTheirReferences()
    {
        $dispatcher = new EventDispatcher();
        $first = new class {
            public function __invoke(): void
            {
            }
        };
        $second = clone $first;
        $ordinary = [$first, '__invoke'];
        $target = $first;
        $referenced = [&$target, '__invoke'];
        $dispatcher->addListener('ordinary', $ordinary);
        $dispatcher->addListener('referenced', $referenced);
        $ordinary[0] = $second;
        $target = $second;

        self::assertSame([[$first, '__invoke']], $dispatcher->getListeners('ordinary'));
        self::assertSame([[$second, '__invoke']], $dispatcher->getListeners('referenced'));
    }

    public function testRegistrationDoesNotResolveLazyListeners()
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->addListener('event', [static function () use (&$calls) {
            ++$calls;

            return new stdClass();
        }, 'onEvent']);

        self::assertSame(0, $calls);
        self::assertTrue($dispatcher->hasListeners('event'));
        self::assertSame(0, $calls);
    }

    public function testRegistrationPreservesSubclassListenerResolution()
    {
        $dispatcher = new class extends EventDispatcher {
            public array $queries = [];

            public function getListeners(?string $eventName = null): array
            {
                $this->queries[] = $eventName;

                return parent::getListeners($eventName);
            }
        };
        $dispatcher->addListener('event', static function () {});
        $dispatcher->dispatch(new stdClass(), 'event');

        self::assertSame(['event'], $dispatcher->queries);
    }

    public function testRegisteredListenersRemainVisibleToTheGarbageCollector()
    {
        $dispatcher = new EventDispatcher();
        $listener = static fn () => $dispatcher;
        $dispatcherReference = WeakReference::create($dispatcher);
        $listenerReference = WeakReference::create($listener);
        $dispatcher->addListener('event', $listener);
        unset($dispatcher, $listener);
        gc_collect_cycles();

        self::assertNull($dispatcherReference->get());
        self::assertNull($listenerReference->get());
    }

    public function testPreservesListenerExceptionIdentity()
    {
        $dispatcher = new EventDispatcher();
        $exception = new RuntimeException('listener');
        $dispatcher->addListener('event', static function () use ($exception) { throw $exception; });

        try {
            $dispatcher->dispatch(new stdClass(), 'event');
            self::fail('The listener must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testPreservesPropagationExceptionIdentity()
    {
        $exception = new RuntimeException('propagation');
        $event = new class($exception) implements StoppableEventInterface {
            public function __construct(private RuntimeException $exception)
            {
            }

            public function isPropagationStopped(): bool
            {
                throw $this->exception;
            }
        };
        $dispatcher = new BoundaryDispatcher();

        try {
            $dispatcher->invokeListeners([static function () { TestCase::fail('Stopped listener ran.'); }], $event);
            self::fail('The event must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testDoesNotReadIteratorKeys()
    {
        $called = 0;
        $listeners = new class([static function () use (&$called) {
            ++$called;
        }]) extends ArrayIterator {
            public function key(): string|int|null
            {
                throw new LogicException('The loop does not use keys.');
            }
        };

        (new BoundaryDispatcher())->invokeListeners($listeners, new stdClass());
        self::assertSame(1, $called);
    }

    public function testStopsWithoutAdvancingPastTheNextYield()
    {
        $trace = [];
        $event = new Event();
        $listeners = (static function () use (&$trace) {
            $trace[] = 'start';
            yield static function (Event $event) use (&$trace) {
                $trace[] = 'first';
                $event->stopPropagation();
            };
            $trace[] = 'second';
            yield static function () { TestCase::fail('Stopped listener ran.'); };
            $trace[] = 'end';
        })();

        (new BoundaryDispatcher())->invokeListeners($listeners, $event);
        self::assertSame(['start', 'first', 'second'], $trace);
    }

    public function testReleasesIteratorAfterEarlyStop()
    {
        $anchor = new stdClass();
        $reference = WeakReference::create($anchor);
        $listeners = (static function () use ($anchor) {
            yield static fn () => $anchor;
        })();
        unset($anchor);
        self::assertNotNull($reference->get());
        $event = new Event();
        $event->stopPropagation();

        (new BoundaryDispatcher())->invokeListeners($listeners, $event);
        unset($listeners);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    #[DataProvider('iteratorMethods')]
    public function testPreservesIteratorExceptionIdentity(string $method)
    {
        $exception = new RuntimeException($method);
        $listeners = new ThrowingListenerIterator($exception, $method);

        try {
            (new BoundaryDispatcher())->invokeListeners($listeners, new stdClass());
            self::fail('The iterator must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public static function iteratorMethods(): iterable
    {
        foreach (['rewind', 'valid', 'current', 'next'] as $method) {
            yield [$method];
        }
    }

    public function testReentrantDispatchKeepsArgumentsSeparate()
    {
        $dispatcher = new EventDispatcher();
        $first = new stdClass();
        $second = new stdClass();
        $trace = [];
        $dispatcher->addListener('inner', static function ($event) use (&$trace) { $trace[] = $event; });
        $dispatcher->addListener('outer', static function ($event) use ($dispatcher, $second, &$trace) {
            $trace[] = $event;
            $dispatcher->dispatch($second, 'inner');
            $trace[] = $event;
        });

        $dispatcher->dispatch($first, 'outer');
        self::assertSame([$first, $second, $first], $trace);
    }

    public function testSelectedBackendActuallyCallsTheListener()
    {
        $dispatcher = new EventDispatcher();
        $frames = [];
        $dispatcher->addListener('event', static function () use (&$frames) {
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        });
        $dispatcher->dispatch(new stdClass(), 'event');

        self::assertNotEmpty($frames);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_call_listeners', $frames, true));
    }

    public function testListenerReferencesUpdateTheFollowingListenerArguments()
    {
        $dispatcher = new EventDispatcher();
        $original = new stdClass();
        $replacement = new stdClass();
        $received = null;
        $dispatcher->addListener('event', static function (&$event, &$name) use ($replacement) {
            $event = $replacement;
            $name = 'changed';
        });
        $dispatcher->addListener('event', static function ($event, $name) use (&$received) {
            $received = [$event, $name];
        });

        self::assertSame($original, $dispatcher->dispatch($original, 'event'));
        self::assertSame([$replacement, 'changed'], $received);
    }
}

final class BoundaryDispatcher extends EventDispatcher
{
    public function invokeListeners(iterable $listeners, object $event): void
    {
        $this->callListeners($listeners, 'event', $event);
    }
}

final class ThrowingListenerIterator implements Iterator
{
    private int $position = 0;

    public function __construct(private RuntimeException $exception, private string $method)
    {
    }

    public function rewind(): void
    {
        $this->check('rewind');
        $this->position = 0;
    }

    public function valid(): bool
    {
        $this->check('valid');

        return 0 === $this->position;
    }

    public function current(): mixed
    {
        $this->check('current');

        return static function () {};
    }

    public function key(): mixed
    {
        throw new LogicException('The loop does not use keys.');
    }

    public function next(): void
    {
        $this->check('next');
        ++$this->position;
    }

    private function check(string $method): void
    {
        if ($method === $this->method) {
            throw $this->exception;
        }
    }
}
