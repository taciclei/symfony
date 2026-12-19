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
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher;
use Symfony\Component\EventDispatcher\Debug\WrappedListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\ImmutableEventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Component\Stopwatch\StopwatchEvent;
use Symfony\Contracts\EventDispatcher\Event;

final class DebugDispatcherBoundaryTest extends TestCase
{
    public function testDispatchUsesNativePreparationInvocationAndPostProcessing()
    {
        $inner = new class extends EventDispatcher {
            public array $frames = [];

            public function getListeners(?string $eventName = null): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::getListeners($eventName);
            }
        };
        $logger = new DebugBoundaryLogger();
        $dispatcher = new TraceableEventDispatcher($inner, new Stopwatch(), $logger);
        $frames = [];
        $dispatcher->addListener('event', static function () use (&$frames) {
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        });
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_debug_pre_process', $inner->frames, true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_debug_call', $frames, true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_debug_post_process', $logger->frames[0], true));
        self::assertCount(1, $dispatcher->getCalledListeners());
    }

    public function testWrappedInfoUsesNativePriorityLookupAndRetriesNull()
    {
        $inner = new class extends EventDispatcher {
            public array $frames = [];
            public int $reads = 0;

            public function getListenerPriority(string $eventName, callable|array $listener): ?int
            {
                ++$this->reads;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->reads < 2 ? null : 7;
            }
        };
        $wrapped = new WrappedListener(static function () {}, null, new Stopwatch(), $inner);
        self::assertNull($wrapped->getInfo('first')['priority']);
        self::assertSame(7, $wrapped->getInfo('second')['priority']);
        self::assertSame(7, $wrapped->getInfo('third')['priority']);
        self::assertSame(2, $inner->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_wrapped_info', $inner->frames, true));
    }

    public function testWrappedPriorityFailureMarksCalledBeforeInvokingAnything()
    {
        $error = new RuntimeException('priority');
        $inner = new class($error) extends EventDispatcher {
            public function __construct(private Throwable $error)
            {
                parent::__construct();
            }

            public function getListenerPriority(string $eventName, callable|array $listener): ?int
            {
                throw $this->error;
            }
        };
        $called = false;
        $wrapped = new WrappedListener(static function () use (&$called) { $called = true; }, null, new Stopwatch(), $inner);
        try {
            $wrapped(new Event(), 'event', $inner);
            self::fail('The priority lookup must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertTrue($wrapped->wasCalled());
        self::assertFalse($called);
        self::assertFalse($wrapped->stoppedPropagation());
    }

    public function testWrappedThrowingListenerDoesNotRecordStoppedPropagation()
    {
        $error = new RuntimeException('listener');
        $stopwatch = new Stopwatch();
        $wrapped = new WrappedListener(static function (Event $event) use ($error) {
            $event->stopPropagation();
            throw $error;
        }, 'listener', $stopwatch);
        try {
            $wrapped(new Event(), 'event', new EventDispatcher());
            self::fail('The listener must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertTrue($wrapped->wasCalled());
        self::assertFalse($wrapped->stoppedPropagation());
        self::assertFalse($stopwatch->isStarted('listener'));
    }

    public function testStopwatchExceptionKeepsTheListenerExceptionAsPrevious()
    {
        $listenerError = new RuntimeException('listener');
        $stopError = new LogicException('stopwatch');
        $timer = $this->createStub(StopwatchEvent::class);
        $timer->method('isStarted')->willReturn(true);
        $timer->method('stop')->willThrowException($stopError);
        $stopwatch = $this->createStub(Stopwatch::class);
        $stopwatch->method('start')->willReturn($timer);
        $wrapped = new WrappedListener(static fn () => throw $listenerError, null, $stopwatch);
        try {
            $wrapped(new Event(), 'event', new EventDispatcher());
            self::fail('Stopping must throw.');
        } catch (LogicException $caught) {
            self::assertSame($stopError, $caught);
            self::assertSame($listenerError, $caught->getPrevious());
        }
    }

    public function testWrappedReferenceArgumentsStayLocalToTheWrapper()
    {
        $inner = new EventDispatcher();
        $wrapped = new WrappedListener(static function (object &$event, string &$name, object &$dispatcher) {
            $event = new Event();
            $event->stopPropagation();
            $name = 'changed';
            $dispatcher = new stdClass();
        }, null, new Stopwatch());
        $event = new Event();
        $wrapped($event, 'event', $inner);
        self::assertFalse($event->isPropagationStopped());
        self::assertTrue($wrapped->stoppedPropagation());
    }

    public function testProtectedHooksAndFinallyKeepExceptionOrder()
    {
        $listenerError = new RuntimeException('listener');
        $afterError = new LogicException('after');
        $dispatcher = new DebugBoundaryTraceable(new EventDispatcher(), new Stopwatch());
        $dispatcher->afterError = $afterError;
        $dispatcher->addListener('event', static fn () => throw $listenerError);
        try {
            $dispatcher->dispatch(new Event(), 'event');
            self::fail('The after hook must throw.');
        } catch (LogicException $caught) {
            self::assertSame($afterError, $caught);
            self::assertSame($listenerError, $caught->getPrevious());
        }
        self::assertSame(['before:event', 'after:event'], $dispatcher->hooks);
        self::assertCount(1, $dispatcher->getCalledListeners());
        self::assertSame(0, (new ReflectionProperty(TraceableEventDispatcher::class, 'callStack'))->getValue($dispatcher)->count());
    }

    public function testBeforeHookFailureStillCleansTheStackWithoutCallingAfter()
    {
        $dispatcher = new DebugBoundaryTraceable(new EventDispatcher(), new Stopwatch());
        $dispatcher->beforeError = new RuntimeException('before');
        $dispatcher->addListener('event', static function () {});
        try {
            $dispatcher->dispatch(new Event(), 'event');
            self::fail('The before hook must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($dispatcher->beforeError, $caught);
        }
        self::assertSame(['before:event'], $dispatcher->hooks);
        self::assertSame([], $dispatcher->getCalledListeners());
        self::assertCount(1, $dispatcher->getNotCalledListeners());
    }

    public function testDisabledTracingPassesTheOriginalNullNameAndReturnValue()
    {
        $inner = new class extends EventDispatcher {
            public ?string $name = 'unset';

            public function dispatch(object $event, ?string $eventName = null): object
            {
                $this->name = $eventName;

                return $this;
            }
        };
        $dispatcher = new DebugBoundaryTraceable($inner, new Stopwatch(), null, null, static fn () => true);
        self::assertSame($inner, $dispatcher->dispatch(new Event()));
        self::assertNull($inner->name);
        self::assertSame([], $dispatcher->hooks);
        self::assertSame([], $dispatcher->getCalledListeners());
        self::assertSame([], $dispatcher->getOrphanedEvents());
    }

    public function testReportsKeepRequestBucketsAndRepeatedInvocationCounts()
    {
        $stack = new RequestStack();
        $first = new Request();
        $second = new Request();
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch(), null, $stack);
        $dispatcher->addListener('0', static function () {});
        $stack->push($first);
        $dispatcher->dispatch(new Event(), '0');
        $dispatcher->dispatch(new Event(), 'missing');
        $stack->push($second);
        $dispatcher->dispatch(new Event(), '0');
        $dispatcher->dispatch(new Event(), '0');
        $dispatcher->dispatch(new Event(), "missing\0\xff");
        self::assertCount(1, $dispatcher->getCalledListeners($first));
        self::assertCount(2, $dispatcher->getCalledListeners($second));
        self::assertCount(3, $dispatcher->getCalledListeners());
        self::assertSame(['missing'], $dispatcher->getOrphanedEvents($first));
        self::assertSame(["missing\0\xff"], $dispatcher->getOrphanedEvents($second));
        self::assertSame(['missing', "missing\0\xff"], $dispatcher->getOrphanedEvents());
        self::assertSame([], $dispatcher->getCalledListeners(new Request()));
        self::assertSame([], $dispatcher->getOrphanedEvents(new Request()));
    }

    public function testNotCalledReportsPreserveSortKeysAndCallableIdentityAcrossEvents()
    {
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch());
        $dispatcher->addListener('z', $same = static function () {}, 100);
        $dispatcher->addListener('a', $same, -10);
        $dispatcher->addListener('a', static function () {}, \PHP_INT_MIN);
        $dispatcher->addListener('a', static function () {}, \PHP_INT_MAX);
        $reports = $dispatcher->getNotCalledListeners();
        self::assertSame([3, 1, 2, 0], array_keys($reports));
        self::assertSame([\PHP_INT_MAX, -10, \PHP_INT_MIN, 100], array_column($reports, 'priority'));
        $dispatcher->dispatch(new Event(), 'z');
        self::assertSame([\PHP_INT_MAX, \PHP_INT_MIN], array_column($dispatcher->getNotCalledListeners(), 'priority'));
    }

    public function testEqualClosureCallablesRemainDistinctInReports()
    {
        $service = new class {
            public function onEvent(): void
            {
            }
        };
        $first = $service->onEvent(...);
        $second = $service->onEvent(...);
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch());
        $dispatcher->addListener('first', $first);
        $dispatcher->addListener('second', $second);
        $dispatcher->dispatch(new Event(), 'first');
        self::assertSame(['second'], array_column($dispatcher->getNotCalledListeners(), 'event'));
    }

    public function testUncalledLookupFailureKeepsTheOriginalLogContext()
    {
        $error = new RuntimeException('lookup');
        $inner = new class($error) extends EventDispatcher {
            public function __construct(private Throwable $error)
            {
                parent::__construct();
            }

            public function getListeners(?string $eventName = null): array
            {
                throw $this->error;
            }
        };
        $logger = new DebugBoundaryLogger();
        $dispatcher = new TraceableEventDispatcher(new ImmutableEventDispatcher($inner), new Stopwatch(), $logger);
        self::assertSame([], $dispatcher->getNotCalledListeners());
        self::assertSame([['info', 'An exception was thrown while getting the uncalled listeners.', ['exception' => $error]]], $logger->entries);
    }

    public function testLoggerFailureLeavesTheSamePartialCollection()
    {
        $logger = new DebugBoundaryLogger();
        $error = new RuntimeException('logger');
        $logger->callback = static fn () => throw $error;
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch(), $logger);
        $dispatcher->addListener('event', static function () {});
        try {
            $dispatcher->dispatch(new Event(), 'event');
            self::fail('Logging must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame([], $dispatcher->getCalledListeners());
        self::assertCount(1, (new ReflectionProperty(TraceableEventDispatcher::class, 'callStack'))->getValue($dispatcher));
        $dispatcher->reset();
        self::assertSame([], $dispatcher->getOrphanedEvents());
    }

    public function testResetReleasesTheCollectedOriginalListener()
    {
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch());
        $listener = new class {
            public function __invoke(): void
            {
            }
        };
        $reference = WeakReference::create($listener);
        $dispatcher->addListener('event', $listener);
        $dispatcher->dispatch(new Event(), 'event');
        $dispatcher->removeListener('event', $listener);
        unset($listener);
        self::assertNotNull($reference->get());
        $dispatcher->reset();
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testWrappedInvocationPreservesMissingIntrospectionErrors()
    {
        $dispatcher = new class implements Symfony\Contracts\EventDispatcher\EventDispatcherInterface {
            public function dispatch(object $event, ?string $eventName = null): object
            {
                return $event;
            }
        };
        $wrapped = new WrappedListener(static function () {}, null, new Stopwatch());
        $this->expectException(Error::class);
        $this->expectExceptionMessage('getListenerPriority()');
        $wrapped(new Event(), 'event', $dispatcher);
    }

    public function testWrappedInvocationAllowsMagicIntrospection()
    {
        $dispatcher = new class implements Symfony\Contracts\EventDispatcher\EventDispatcherInterface {
            public function dispatch(object $event, ?string $eventName = null): object
            {
                return $event;
            }

            public function __call(string $method, array $arguments): mixed
            {
                return 9;
            }
        };
        $wrapped = new WrappedListener(static function () {}, null, new Stopwatch());
        $wrapped(new Event(), 'event', $dispatcher);
        self::assertSame(9, $wrapped->getInfo('event')['priority']);
    }

    public function testResetDuringListenerLookupKeepsTheEngineError()
    {
        $inner = new class extends EventDispatcher {
            public TraceableEventDispatcher $trace;

            public function getListeners(?string $eventName = null): array
            {
                $this->trace->reset();

                return parent::getListeners($eventName);
            }
        };
        $dispatcher = $inner->trace = new TraceableEventDispatcher($inner, new Stopwatch());
        $dispatcher->addListener('event', static function () {});
        $this->expectException(TypeError::class);
        $dispatcher->dispatch(new Event(), 'event');
    }

    public function testInvalidWrappedCallableKeepsTheEngineError()
    {
        $wrapped = new WrappedListener([new stdClass(), 'missing'], null, new Stopwatch());
        try {
            $wrapped(new Event(), 'event', new EventDispatcher());
            self::fail('The invalid callable must throw.');
        } catch (Error $error) {
            self::assertSame('Call to undefined method stdClass::missing()', $error->getMessage());
        }
    }

    public function testNestedRequestsKeepTheirOwnCollectedListeners()
    {
        $stack = new RequestStack();
        $outer = new Request();
        $inner = new Request();
        $stack->push($outer);
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch(), null, $stack);
        $dispatcher->addListener('outer', static function () use ($dispatcher, $stack, $inner) {
            $stack->push($inner);
            try {
                $dispatcher->dispatch(new Event(), 'inner');
            } finally {
                $stack->pop();
            }
        });
        $dispatcher->addListener('inner', static function () {});
        $dispatcher->dispatch(new Event(), 'outer');
        self::assertSame(['outer'], array_column($dispatcher->getCalledListeners($outer), 'event'));
        self::assertSame(['inner'], array_column($dispatcher->getCalledListeners($inner), 'event'));
        self::assertSame(['inner'], array_column($dispatcher->getNotCalledListeners($outer), 'event'));
        self::assertSame(['outer'], array_column($dispatcher->getNotCalledListeners($inner), 'event'));
    }

    public function testUncalledSortingPreservesBinaryNamesAndStableEqualPriorities()
    {
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch());
        $dispatcher->addListener("b\0\xff", static function () {}, 1);
        $dispatcher->addListener("a\xff", static function () {}, 1);
        $dispatcher->addListener("a\xff", static function () {}, 1);
        $listeners = $dispatcher->getNotCalledListeners();
        self::assertSame([1, 2, 0], array_keys($listeners));
        self::assertSame(["a\xff", "a\xff", "b\0\xff"], array_column($listeners, 'event'));
    }

    public function testRepeatedCallsKeepOneAggregatePerOriginalListener()
    {
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch());
        $dispatcher->addListener('event', static function () {});
        for ($i = 0; $i < 50; ++$i) {
            $dispatcher->dispatch(new Event(), 'event');
        }
        $infos = (new ReflectionProperty(TraceableEventDispatcher::class, 'calledListenerInfos'))->getValue($dispatcher);
        self::assertCount(1, $infos[0]['event']);
        self::assertSame(50, $infos[0]['event'][0]['count']);
        self::assertCount(50, $dispatcher->getCalledListeners());
    }
}

final class DebugBoundaryLogger extends AbstractLogger
{
    public array $entries = [];
    public array $frames = [];
    public ?Closure $callback = null;

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->entries[] = [$level, $message, $context];
        $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        $this->callback?->__invoke();
    }
}

class DebugBoundaryTraceable extends TraceableEventDispatcher
{
    public array $hooks = [];
    public ?Throwable $beforeError = null;
    public ?Throwable $afterError = null;

    protected function beforeDispatch(string $eventName, object $event): void
    {
        $this->hooks[] = 'before:'.$eventName;
        if ($this->beforeError) {
            throw $this->beforeError;
        }
    }

    protected function afterDispatch(string $eventName, object $event): void
    {
        $this->hooks[] = 'after:'.$eventName;
        if ($this->afterError) {
            throw $this->afterError;
        }
    }
}
