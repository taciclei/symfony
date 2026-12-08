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
    public function testPreservesEventNameBytes(string $name): void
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
    }

    public function testPreservesListenerExceptionIdentity(): void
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

    public function testPreservesPropagationExceptionIdentity(): void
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

    public function testDoesNotReadIteratorKeys(): void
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

    public function testStopsWithoutAdvancingPastTheNextYield(): void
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

    public function testReleasesIteratorAfterEarlyStop(): void
    {
        $anchor = new stdClass();
        $reference = WeakReference::create($anchor);
        $listeners = (static function () {
            yield static function () {};
        })();
        unset($anchor);
        $event = new Event();
        $event->stopPropagation();

        (new BoundaryDispatcher())->invokeListeners($listeners, $event);
        unset($listeners);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    #[DataProvider('iteratorMethods')]
    public function testPreservesIteratorExceptionIdentity(string $method): void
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

    public function testReentrantDispatchKeepsArgumentsSeparate(): void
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

    public function testSelectedBackendActuallyCallsTheListener(): void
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

    public function testListenerReferencesUpdateTheFollowingListenerArguments(): void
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
