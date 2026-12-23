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
use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

final class CompiledListenerTest extends TestCase
{
    public function testResettingACloneInsideAListenerPreservesWarmReferenceArguments()
    {
        foreach ([new stdClass(), new Event()] as $event) {
            foreach ([1, 2] as $resetAt) {
                $service = new class($resetAt) {
                    private int $calls = 0;

                    public function __construct(private int $resetAt)
                    {
                    }

                    public function handle(object &$event, string $name, CompiledEventDispatcher $dispatcher): void
                    {
                        if (++$this->calls === $this->resetAt) {
                            (clone $dispatcher)->shutdown();
                        }
                        $event = new stdClass();
                    }
                };
                $dispatcher = $this->dispatcher($service, ['handle']);
                // The first, variadic call receives a copy. A resolved closure can
                // replace the dispatch argument on every subsequent invocation.
                self::assertSame($event, $dispatcher->dispatch($event, 'item'));
                self::assertNotSame($event, $dispatcher->dispatch($event, 'item'));
                self::assertNotSame($event, $dispatcher->dispatch($event, 'item'));
            }
        }
    }

    public function testLocatorCanResetACloneWhileResolvingAnotherService()
    {
        $locator = new class implements ContainerInterface {
            public CompiledEventDispatcher $dispatcher;
            public array $requests = [];

            public function has(string $id): bool
            {
                return true;
            }

            public function get(string $id): object
            {
                $this->requests[] = $id;
                if ('second' === $id) {
                    (clone $this->dispatcher)->shutdown();
                }

                return $this;
            }

            public function listen(): void
            {
            }
        };
        $locator->dispatcher = new CompiledEventDispatcher([
            'one' => [[['first', 'listen']]],
            'two' => [[['second', 'listen']]],
            'three' => [[['first', 'listen']]],
        ], $locator);
        foreach (['one', 'two', 'three'] as $name) {
            $locator->dispatcher->dispatch(new stdClass(), $name);
        }
        self::assertSame(['first', 'second'], $locator->requests);
    }

    public function testSuspendedDispatchFinishesItsOwnListAfterShutdown()
    {
        $service = new class {
            public array $calls = [];
            public bool $suspend = false;

            public function start(object $event, string $name): void
            {
                $this->calls[] = ['start', $event, $name];
                if ($this->suspend) {
                    $this->suspend = false;
                    Fiber::suspend($event);
                }
            }

            public function finish(object $event, string $name): void
            {
                $this->calls[] = ['finish', $event, $name];
            }
        };
        $name = "x\0\xff";
        $dispatcher = $this->dispatcher($service, ['start', 'finish'], $name);
        $dispatcher->dispatch(new stdClass(), $name);
        $service->calls = [];
        $service->suspend = true;
        $outer = new stdClass();
        $inner = new stdClass();
        $fiber = new Fiber(static fn () => $dispatcher->dispatch($outer, $name));
        self::assertSame($outer, $fiber->start());
        $dispatcher->shutdown();
        self::assertSame($inner, $dispatcher->dispatch($inner, $name));
        $fiber->resume();
        self::assertSame($outer, $fiber->getReturn());
        self::assertSame([['start', $outer, $name], ['start', $inner, $name], ['finish', $inner, $name], ['finish', $outer, $name]], $service->calls);
    }

    public function testExceptionInAWarmListenerNeverRetriesThePrefix()
    {
        $service = new class {
            public array $calls = [];
            public ?Throwable $error = null;

            public function first(): void
            {
                $this->calls[] = 1;
            }

            public function second(): void
            {
                $this->calls[] = 2;
                if ($this->error) {
                    throw $this->error;
                }
            }

            public function third(): void
            {
                $this->calls[] = 3;
            }
        };
        $dispatcher = $this->dispatcher($service, ['first', 'second', 'third'], '0');
        $dispatcher->dispatch(new stdClass(), '0');
        $service->error = new LogicException();
        try {
            $dispatcher->dispatch(new stdClass(), '0');
            self::fail('Expected the listener exception.');
        } catch (LogicException $e) {
            self::assertSame($service->error, $e);
        }
        self::assertSame([1, 2, 3, 1, 2], $service->calls);
    }

    public function testReferenceInTheLastSlotFallsBackBeforeTheFirstCall()
    {
        $service = new class {
            public int $calls = 0;

            public function first(): void
            {
                ++$this->calls;
            }

            public function replace(object &$event): void
            {
                $event = new stdClass();
            }
        };
        $dispatcher = $this->dispatcher($service, ['first', 'replace']);
        $event = new stdClass();
        self::assertSame($event, $dispatcher->dispatch($event, 'item'));
        self::assertNotSame($event, $dispatcher->dispatch($event, 'item'));
        self::assertSame(2, $service->calls);
    }

    public function testPropagationReadsTheLiveEventOnceBeforeEachListener()
    {
        $event = new class implements StoppableEventInterface {
            public array $trace = [];
            public bool $stop = false;

            public function isPropagationStopped(): bool
            {
                $this->trace[] = 'check';

                return $this->stop;
            }
        };
        $service = new class {
            public function start(object $event): void
            {
                $event->trace[] = 'start';
                $event->stop = true;
            }

            public function finish(object $event): void
            {
                $event->trace[] = 'finish';
            }
        };
        $dispatcher = $this->dispatcher($service, ['start', 'finish']);
        for ($i = 0; $i < 2; ++$i) {
            $event->stop = false;
            $event->trace = [];
            self::assertSame($event, $dispatcher->dispatch($event, 'item'));
            self::assertSame(['check', 'start', 'check'], $event->trace);
        }
        $event->trace = [];
        self::assertSame($event, $dispatcher->dispatch($event, 'item'));
        self::assertSame(['check'], $event->trace);
    }

    public function testResetFromThePropagationCheckKeepsTheCurrentCallback()
    {
        $service = new class {
            public int $calls = 0;

            public function handle(): void
            {
                ++$this->calls;
            }
        };
        $dispatcher = $this->dispatcher($service, ['handle']);
        $dispatcher->dispatch(new stdClass(), 'item');
        $event = new class($dispatcher) implements StoppableEventInterface {
            public function __construct(private CompiledEventDispatcher $dispatcher)
            {
            }

            public function isPropagationStopped(): bool
            {
                $this->dispatcher->shutdown();

                return false;
            }
        };
        self::assertSame($event, $dispatcher->dispatch($event, 'item'));
        self::assertSame(2, $service->calls);
        self::assertCount(1, $dispatcher->getListeners('item'));
    }

    public function testReentrantGroupIterationDoesNotCollapseAnIncompleteList()
    {
        $locator = new class implements ContainerInterface {
            public array $called = [];

            public function get(string $id): object
            {
                return $this;
            }

            public function has(string $id): bool
            {
                return true;
            }

            public function first(): void
            {
                $this->called[] = 1;
            }

            public function second(): void
            {
                $this->called[] = 2;
            }
        };
        $group = (static function () use (&$dispatcher) {
            yield ['service', 'first'];
            $dispatcher->dispatch(new stdClass(), 'item');
            yield ['service', 'second'];
        })();
        $dispatcher = new CompiledEventDispatcher(['item' => [0 => $group]], $locator);
        $dispatcher->dispatch(new stdClass(), 'item');
        $dispatcher->dispatch(new stdClass(), 'item');
        self::assertSame([1, 1, 2, 1, 2], $locator->called);
    }

    private function dispatcher(object $service, array $methods, string $name = 'item'): CompiledEventDispatcher
    {
        $locator = new class($service) implements ContainerInterface {
            public function __construct(private object $service)
            {
            }

            public function has(string $id): bool
            {
                return true;
            }

            public function get(string $id): object
            {
                return $this->service;
            }
        };

        return new CompiledEventDispatcher([$name => [array_map(static fn ($method) => ['service', $method], $methods)]], $locator);
    }
}
