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
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher;
use Symfony\Component\EventDispatcher\Debug\WrappedListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * A retained exception keeps the arguments of its frames, and a factory runs
 * inside the frame that called it. Neither may tie a clone to its original.
 */
final class DispatcherCloneIsolationTest extends TestCase
{
    private string|false $ignoreArgs;

    protected function setUp(): void
    {
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArgs);
    }

    #[DataProvider('compiledOperations')]
    public function testShutdownOfACompiledCloneKeepsTheOriginal(Closure $operation, bool $active)
    {
        $added = static function () {};
        $dispatcher = null;
        $locator = new ServiceLocator(['broken' => static function () use (&$dispatcher, $active) {
            if ($active) {
                (clone $dispatcher)->shutdown();
            }

            throw new LogicException('service');
        }]);
        $dispatcher = new CompiledEventDispatcher(['item' => [0 => [['broken', 'handle']]]], $locator);
        @$dispatcher->addListener('added', $added);
        $exception = self::catch(static fn () => $operation($dispatcher));
        if (!$active) {
            (clone $dispatcher)->shutdown();
        }

        self::assertSame('service', $exception->getMessage());
        self::assertSame([$added], $dispatcher->getListeners('added'));
    }

    public static function compiledOperations(): iterable
    {
        foreach (['retained exception' => false, 'active frame' => true] as $name => $active) {
            yield "getListeners, $name" => [static fn ($d) => $d->getListeners(), $active];
            yield "getListenerPriority, $name" => [static fn ($d) => $d->getListenerPriority('item', [new ArrayObject(), 'count']), $active];
            yield "hasListeners, $name" => [static function ($d) {
                @$d->removeListener('item', [new ArrayObject(), 'count']);
                $d->hasListeners('item');
            }, $active];
            yield "dispatch, $name" => [static fn ($d) => $d->dispatch(new stdClass(), 'item'), $active];
        }
    }

    public function testACompiledCloneKeepsItsServicesAfterAFailedThaw()
    {
        $calls = 0;
        $locator = new ServiceLocator([
            'good' => static function () use (&$calls) {
                ++$calls;

                return new ArrayObject();
            },
            'broken' => static fn () => throw new LogicException('service'),
        ]);
        $dispatcher = new CompiledEventDispatcher(['a' => [0 => [['good', 'count']]], 'b' => [0 => [['broken', 'count']]]], $locator);
        $exception = self::catch(static fn () => $dispatcher->getListeners());
        $clone = clone $dispatcher;
        $clone->shutdown();
        $clone->getListeners('a');
        $dispatcher->getListeners('a');
        self::assertSame(2, $calls);
        self::assertSame('service', $exception->getMessage());
    }

    #[DataProvider('registryOperations')]
    public function testRegistryOfACloneIsIndependent(Closure $operation, string $class, bool $active)
    {
        $dispatcher = 'child' === $class ? new class extends EventDispatcher {} : new EventDispatcher();
        $keep = static function () {};
        $dispatcher->addListener('keep', $keep);
        $dispatcher->dispatch(new stdClass(), 'keep');
        $dispatcher->getListeners('keep');
        $alter = static function () use ($dispatcher, $keep) {
            $clone = clone $dispatcher;
            $clone->addListener('clone', $keep);
            $clone->removeListener('keep', $keep);
        };
        $factory = static function () use ($alter, $active) {
            if ($active) {
                $alter();
            }

            throw new LogicException('factory');
        };
        $dispatcher->addListener('item', [$factory, 'handle']);
        $exception = self::catch(static fn () => $operation($dispatcher, $factory));
        if (!$active) {
            $alter();
        }

        self::assertSame('factory', $exception->getMessage());
        self::assertFalse($dispatcher->hasListeners('clone'));
        self::assertSame([$keep], $dispatcher->getListeners('keep'));
    }

    public static function registryOperations(): iterable
    {
        $deferred = static fn ($d) => $d->removeListener('item', [new ArrayObject(), 'count']);
        $operations = [
            'getListeners' => static fn ($d) => $d->getListeners('item'),
            'all listeners' => static fn ($d) => $d->getListeners(),
            'getListenerPriority' => static fn ($d) => $d->getListenerPriority('item', [new ArrayObject(), 'count']),
            'removeListener' => static fn ($d, $factory) => $d->removeListener('item', [$factory, 'handle']),
            'hasListeners' => static function ($d) use ($deferred) {
                $deferred($d);
                $d->hasListeners('item');
            },
            'dispatch' => static fn ($d) => $d->dispatch(new stdClass(), 'item'),
            'dispatch after a removal' => static function ($d) use ($deferred) {
                $deferred($d);
                $d->dispatch(new stdClass(), 'item');
            },
        ];
        foreach ($operations as $name => $operation) {
            foreach (['exact', 'child'] as $class) {
                yield "$name, $class, retained exception" => [$operation, $class, false];
                yield "$name, $class, active frame" => [$operation, $class, true];
            }
        }
    }

    public function testARetainedExceptionDoesNotShareLazyListenersOfOtherEvents()
    {
        $dispatcher = new EventDispatcher();
        $listener = static function () {};
        $calls = 0;
        $dispatcher->addListener('item', [static function () use (&$calls) {
            ++$calls;

            return new ArrayObject();
        }, 'count']);
        $dispatcher->addListener('broken', static fn () => throw new LogicException('listener'));
        // Prepare the list without resolving the factory.
        $stopped = new Event();
        $stopped->stopPropagation();
        $dispatcher->dispatch($stopped, 'item');
        $exception = self::catch(static fn () => $dispatcher->dispatch(new stdClass(), 'broken'));
        $dispatcher->addListener('item', $listener);
        // The discarded wrapper refers to itself.
        gc_collect_cycles();
        $clone = clone $dispatcher;
        $clone->addListener('item', $listener);
        $dispatcher->getListeners('item');
        $clone->getListeners('item');
        self::assertSame(2, $calls, $exception->getMessage());
    }

    #[DataProvider('scopedOperations')]
    public function testMergedEventsOfAScopedCloneStayInTheClone(Closure $operation, bool $active)
    {
        $inner = new EventDispatcher();
        $listener = static function () {};
        $scoped = new ScopedEventDispatcher($inner);
        $alter = static fn () => (clone $scoped)->addListener('other', $listener);
        $inner->addListener('item', [static function () use ($alter, $active) {
            if ($active) {
                $alter();
            }

            throw new LogicException('factory');
        }, 'handle']);
        $exception = self::catch(static fn () => $operation($scoped));
        if (!$active) {
            $alter();
        }
        // An event merged by mistake no longer reads the wrapped dispatcher.
        $inner->addListener('other', $listener);

        self::assertSame('factory', $exception->getMessage());
        self::assertSame([$listener], $scoped->getListeners('other'));
    }

    public static function scopedOperations(): iterable
    {
        foreach (['retained exception' => false, 'active frame' => true] as $name => $active) {
            yield "getListeners, $name" => [static fn ($d) => $d->getListeners('item'), $active];
            yield "all listeners, $name" => [static fn ($d) => $d->getListeners(), $active];
            yield "getListenerPriority, $name" => [static fn ($d) => $d->getListenerPriority('item', [new ArrayObject(), 'count']), $active];
            yield "dispatch, $name" => [static fn ($d) => $d->dispatch(new stdClass(), 'item'), $active];
            yield "addListener, $name" => [static fn ($d) => $d->addListener('item', static function () {}), $active];
        }
    }

    #[DataProvider('stages')]
    public function testResettingATraceableCloneKeepsTheReport(string $stage, bool $active)
    {
        $inner = new class extends EventDispatcher {
            public ?Closure $fail = null;

            public function getListeners(?string $eventName = null): array
            {
                $this->fail?->__invoke('getListeners');

                return parent::getListeners($eventName);
            }

            public function hasListeners(?string $eventName = null): bool
            {
                $this->fail?->__invoke('hasListeners');

                return parent::hasListeners($eventName);
            }

            public function getListenerPriority(string $eventName, callable|array $listener): ?int
            {
                $this->fail?->__invoke('getListenerPriority');

                return parent::getListenerPriority($eventName, $listener);
            }
        };
        $dispatcher = new TraceableEventDispatcher($inner, new Stopwatch());
        $inner->addListener('item', static function () {});
        $dispatcher->dispatch(new Event(), 'item');
        $dispatcher->dispatch(new Event(), 'orphan');
        $inner->fail = static function (string $method) use ($stage, $active, $dispatcher, $inner) {
            if ($method === $stage) {
                $inner->fail = null;
                if ($active) {
                    (clone $dispatcher)->reset();
                }

                throw new LogicException($stage);
            }
        };
        $exception = self::catch(static fn () => $dispatcher->dispatch(new Event(), 'item'));
        if (!$active) {
            (clone $dispatcher)->reset();
        }

        self::assertSame($stage, $exception->getMessage());
        self::assertSame(['orphan'], $dispatcher->getOrphanedEvents());
        // A listener is marked as called before its priority is read.
        self::assertCount('getListenerPriority' === $stage ? 2 : 1, $dispatcher->getCalledListeners());
    }

    public static function stages(): iterable
    {
        foreach (['hasListeners', 'getListeners', 'getListenerPriority'] as $stage) {
            yield "$stage, retained exception" => [$stage, false];
            yield "$stage, active frame" => [$stage, true];
        }
    }

    public function testALoggerCanResetATraceableCloneDuringTheReport()
    {
        $logger = new class extends Psr\Log\AbstractLogger {
            public ?Closure $run = null;

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->run?->__invoke();
            }
        };
        $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), new Stopwatch(), $logger);
        $dispatcher->addListener('item', static function () {});
        $dispatcher->dispatch(new Event(), 'item');
        $logger->run = static fn () => (clone $dispatcher)->reset();
        $dispatcher->dispatch(new Event(), 'item');
        self::assertCount(2, $dispatcher->getCalledListeners());
    }

    public function testWrappedListenerCloneKeepsItsOwnPriorityAndFlags()
    {
        $dispatcher = new class extends EventDispatcher {
            public ?Closure $run = null;

            public function getListenerPriority(string $eventName, callable|array $listener): ?int
            {
                return $this->run?->__invoke();
            }
        };
        foreach (['getInfo', '__invoke'] as $method) {
            $wrapped = new WrappedListener(static function () {}, null, new Stopwatch(), $dispatcher);
            $call = static fn ($target) => 'getInfo' === $method ? $target->getInfo('item') : $target(new Event(), 'item', $dispatcher);
            $dispatcher->run = static fn () => throw new LogicException('priority');
            $exception = self::catch(static fn () => $call($wrapped));
            $clone = clone $wrapped;
            $dispatcher->run = static fn () => 5;
            self::assertSame(5, $clone->getInfo('item')['priority']);
            $dispatcher->run = static fn () => 7;
            self::assertSame(7, $wrapped->getInfo('item')['priority'], $exception->getMessage());
        }

        $event = new class implements Psr\EventDispatcher\StoppableEventInterface {
            public Closure $check;

            public function isPropagationStopped(): bool
            {
                return ($this->check)();
            }
        };
        $wrapped = new WrappedListener(static function () {}, null, new Stopwatch(), $dispatcher);
        $event->check = static fn () => throw new LogicException('check');
        $exception = self::catch(static fn () => $wrapped($event, 'item', $dispatcher));
        $clone = clone $wrapped;
        $event->check = static fn () => true;
        $clone($event, 'item', $dispatcher);
        self::assertTrue($clone->stoppedPropagation());
        self::assertFalse($wrapped->stoppedPropagation(), $exception->getMessage());
    }

    private static function catch(Closure $operation): LogicException
    {
        try {
            $operation();
        } catch (LogicException $exception) {
            return $exception;
        }
        self::fail('The operation must throw.');
    }
}
