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
use Symfony\Component\EventDispatcher\Debug\WrappedListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\EventDispatcher\Event;

final class OptimizedListenerBoundaryTest extends TestCase
{
    public function testFirstInvocationUsesTheSelectedBackendAndWarmsTheCache()
    {
        $dispatcher = new EventDispatcher();
        $service = new OptimizedListenerService();
        $calls = 0;
        $frames = [];
        $dispatcher->addListener('event', [static function () use ($service, &$calls, &$frames) {
            ++$calls;
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

            return $service;
        }]);

        $dispatcher->dispatch($event = new stdClass(), 'event');
        $cached = self::cache($dispatcher)[0];
        $dispatcher->dispatch($event, 'event');

        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_call_lazy_listener', $frames, true));
        self::assertSame(1, $calls);
        self::assertSame(['invoke', 'invoke'], $service->calls);
        self::assertSame($cached, self::cache($dispatcher)[0]);
        self::assertSame($service, (new ReflectionFunction($cached))->getClosureThis());
    }

    public function testStoppedPropagationDoesNotResolveTheOptimizedListener()
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $service = new OptimizedListenerService();
        $dispatcher->addListener('event', [static function () use (&$calls, $service) {
            ++$calls;

            return $service;
        }]);
        $event = new Event();
        $event->stopPropagation();
        $dispatcher->dispatch($event, 'event');

        self::assertSame(0, $calls);
        self::assertInstanceOf(Closure::class, self::cache($dispatcher)[0]);
        self::assertSame([[$service, '__invoke']], $dispatcher->getListeners('event'));
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(1, $calls);
        self::assertSame(['invoke'], $service->calls);
    }

    public function testFailedFactoryKeepsItsExceptionAndCanBeRetried()
    {
        $dispatcher = new EventDispatcher();
        $exception = new RuntimeException('factory');
        $service = new OptimizedListenerService();
        $calls = 0;
        $dispatcher->addListener('event', [static function () use (&$calls, $exception, $service) {
            if (1 === ++$calls) {
                throw $exception;
            }

            return $service;
        }]);

        try {
            $dispatcher->dispatch(new stdClass(), 'event');
            self::fail('The factory must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
        $dispatcher->dispatch(new stdClass(), 'event');
        $dispatcher->dispatch(new stdClass(), 'event');
        self::assertSame(2, $calls);
        self::assertSame(['invoke', 'invoke'], $service->calls);
    }

    public function testFailedListenerIsCachedBeforeItIsCalled()
    {
        $dispatcher = new EventDispatcher();
        $exception = new RuntimeException('listener');
        $factoryCalls = 0;
        $service = static function () use ($exception) { throw $exception; };
        $dispatcher->addListener('event', [static function () use (&$factoryCalls, $service) {
            ++$factoryCalls;

            return $service;
        }]);

        for ($i = 0; $i < 2; ++$i) {
            try {
                $dispatcher->dispatch(new stdClass(), 'event');
                self::fail('The listener must throw.');
            } catch (RuntimeException $caught) {
                self::assertSame($exception, $caught);
            }
        }
        self::assertSame(1, $factoryCalls);
    }

    public function testFactoryMutationsApplyToTheNextDispatch()
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $removed = static function () use (&$calls) { $calls[] = 'removed'; };
        $added = static function () use (&$calls) { $calls[] = 'added'; };
        $service = new class($calls) {
            public function __construct(private array &$calls)
            {
            }

            public function __invoke(): void
            {
                $this->calls[] = 'lazy';
            }
        };
        $dispatcher->addListener('event', [static function () use ($dispatcher, $removed, $added, $service) {
            $dispatcher->removeListener('event', $removed);
            $dispatcher->addListener('event', $added, 10);

            return $service;
        }]);
        $dispatcher->addListener('event', $removed);

        $dispatcher->dispatch(new stdClass(), 'event');
        self::assertSame(['lazy', 'removed'], $calls);
        $dispatcher->dispatch(new stdClass(), 'event');
        self::assertSame(['lazy', 'removed', 'added', 'lazy'], $calls);
    }

    public function testRecursiveDispatchDuringFactoryResolutionKeepsTheReferences()
    {
        $dispatcher = new EventDispatcher();
        $service = new OptimizedListenerService();
        $calls = 0;
        $dispatcher->addListener('event', [static function () use ($dispatcher, $service, &$calls) {
            if (1 === ++$calls) {
                $dispatcher->dispatch(new stdClass(), 'event');
            }

            return $service;
        }]);

        $dispatcher->dispatch(new stdClass(), 'event');
        $dispatcher->dispatch(new stdClass(), 'event');
        self::assertSame(2, $calls);
        self::assertSame(['invoke', 'invoke', 'invoke'], $service->calls);
    }

    #[DataProvider('lazyMethods')]
    public function testLazyMethodsKeepCallableSemantics(?string $method, string $expected)
    {
        $dispatcher = new EventDispatcher();
        $service = new OptimizedListenerService();
        $dispatcher->addListener('event', [static fn () => $service, $method]);
        $dispatcher->dispatch(new stdClass(), 'event');
        $dispatcher->dispatch(new stdClass(), 'event');

        self::assertSame([$expected, $expected], $service->calls);
    }

    public static function lazyMethods(): iterable
    {
        yield [null, 'invoke'];
        yield ['onEvent', 'event'];
        yield ['missing', 'magic:missing'];
    }

    public function testFactoryAssignmentHonorsTypedPropertyReferences()
    {
        $dispatcher = new EventDispatcher();
        $holder = new class {
            public Closure $factory;
        };
        $holder->factory = static fn () => new OptimizedListenerService();
        $dispatcher->addListener('event', [&$holder->factory]);

        $this->expectException(TypeError::class);
        $dispatcher->dispatch(new stdClass(), 'event');
    }

    public function testCallableCreationKeepsTheDispatcherScope()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('event', [static fn () => EventDispatcher::class, 'getDefaultPriority']);

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('getDefaultPriority(): Argument #1');
        $dispatcher->dispatch(new stdClass(), 'event');
    }

    public function testMethodReferencesChangeOnlyAfterCacheInvalidation()
    {
        $dispatcher = new EventDispatcher();
        $service = new OptimizedListenerService();
        $method = 'onEvent';
        $dispatcher->addListener('event', [static fn () => $service, &$method]);
        $dispatcher->dispatch(new stdClass(), 'event');
        $method = '__invoke';
        $dispatcher->dispatch(new stdClass(), 'event');
        $dispatcher->addListener('event', static function () {});
        $dispatcher->dispatch(new stdClass(), 'event');

        self::assertSame(['event', 'event', 'invoke'], $service->calls);
    }

    public function testColdVariadicArgumentsAndWarmCallableReferencesMatchPhp()
    {
        $dispatcher = new EventDispatcher();
        $service = new class {
            public function __invoke(object &$event, string &$name): void
            {
                $event = new stdClass();
                $name = 'changed';
            }
        };
        $seen = [];
        $dispatcher->addListener('event', [static fn () => $service]);
        $dispatcher->addListener('event', static function ($event, $name) use (&$seen) { $seen[] = [$event, $name]; });
        $event = new stdClass();
        $dispatcher->dispatch($event, 'event');
        $dispatcher->dispatch($event, 'event');

        self::assertSame([$event, 'event'], $seen[0]);
        self::assertNotSame($event, $seen[1][0]);
        self::assertSame('changed', $seen[1][1]);
    }

    public function testUnresolvedWrapperCyclesAreVisibleToGarbageCollection()
    {
        $dispatcher = new EventDispatcher();
        $weak = WeakReference::create($dispatcher);
        $dispatcher->addListener('event', [static fn () => $dispatcher]);
        $event = new Event();
        $event->stopPropagation();
        $dispatcher->dispatch($event, 'event');
        unset($dispatcher);
        gc_collect_cycles();

        self::assertNull($weak->get());
    }

    public function testResolutionReleasesTheFactory()
    {
        $dispatcher = new EventDispatcher();
        $factory = static fn () => new OptimizedListenerService();
        $weak = WeakReference::create($factory);
        $dispatcher->addListener('event', [$factory]);
        unset($factory);
        $dispatcher->dispatch(new stdClass(), 'event');

        self::assertNull($weak->get());
    }

    public function testDebugListenerIdentityIsPreservedInTheOptimizedCache()
    {
        $dispatcher = new EventDispatcher();
        $listener = new WrappedListener(static function () {}, null, new Stopwatch());
        $dispatcher->addListener('event', $listener);
        $dispatcher->dispatch(new Event(), 'event');

        self::assertSame($listener, self::cache($dispatcher)[0]);
        self::assertTrue($listener->wasCalled());
    }

    public function testAutoloadingACallableCanInvalidateTheCacheDuringOptimization()
    {
        $dispatcher = new EventDispatcher();
        $loader = static function ($class) use ($dispatcher) {
            if ('OptimizedAutoloadListener' !== $class) {
                return;
            }
            $dispatcher->addListener('event', static function ($event) { $event->calls[] = 'added'; }, 10);
            eval('class OptimizedAutoloadListener { public static function onEvent($event) { $event->calls[] = "autoload"; } }');
        };
        spl_autoload_register($loader);
        try {
            $dispatcher->addListener('event', ['OptimizedAutoloadListener', 'onEvent']);
            $event = (object) ['calls' => []];
            $dispatcher->dispatch($event, 'event');
            $dispatcher->dispatch($event, 'event');

            self::assertSame(['autoload', 'added', 'autoload', 'added'], $event->calls);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testClonedColdCachesShareTheirListenerReferences()
    {
        $dispatcher = new EventDispatcher();
        $service = new OptimizedListenerService();
        $calls = 0;
        $dispatcher->addListener('event', [static function () use ($service, &$calls) {
            ++$calls;

            return $service;
        }]);
        $event = new Event();
        $event->stopPropagation();
        $dispatcher->dispatch($event, 'event');
        $clone = clone $dispatcher;
        $clone->dispatch(new Event(), 'event');
        $dispatcher->dispatch(new Event(), 'event');

        self::assertSame(1, $calls);
        self::assertSame(['invoke', 'invoke'], $service->calls);
        self::assertSame(self::cache($dispatcher)[0], self::cache($clone)[0]);
    }

    private static function cache(EventDispatcher $dispatcher): array
    {
        return (new ReflectionProperty(EventDispatcher::class, 'optimized'))->getValue($dispatcher)['event'];
    }
}

final class OptimizedListenerService
{
    public array $calls = [];

    public function __invoke(): void
    {
        $this->calls[] = 'invoke';
    }

    public function onEvent(): void
    {
        $this->calls[] = 'event';
    }

    public function __call(string $method, array $arguments): void
    {
        $this->calls[] = 'magic:'.$method;
    }
}
