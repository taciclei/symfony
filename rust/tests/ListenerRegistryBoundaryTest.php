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
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ListenerRegistryBoundaryTest extends TestCase
{
    public function testPriorityLookupSeesListenersAddedByAFactory()
    {
        $dispatcher = new EventDispatcher();
        $target = new RegistryListener();
        $other = new RegistryListener();
        $dispatcher->addListener('event', [static function () use ($dispatcher, $target, $other) {
            $dispatcher->addListener('event', [$target, 'onEvent'], 7);

            return $other;
        }, 'onEvent'], 7);

        self::assertSame(7, $dispatcher->getListenerPriority('event', [$target, 'onEvent']));
        self::assertSame([[$other, 'onEvent'], [$target, 'onEvent']], $dispatcher->getListeners('event'));
    }

    public function testSortingRestartsAfterAFactoryReplacesAPriorityBucket()
    {
        $dispatcher = new EventDispatcher();
        $first = new RegistryListener();
        $removed = new RegistryListener();
        $added = new RegistryListener();
        $dispatcher->addListener('event', [static function () use ($dispatcher, $first, $removed, $added) {
            $dispatcher->removeListener('event', [$removed, 'onEvent']);
            $dispatcher->addListener('event', [$added, 'onEvent'], 10);

            return $first;
        }, 'onEvent']);
        $dispatcher->addListener('event', [$removed, 'onEvent'], 10);

        self::assertSame([[$added, 'onEvent'], [$first, 'onEvent']], $dispatcher->getListeners('event'));
        self::assertNull($dispatcher->getListenerPriority('event', [$removed, 'onEvent']));
    }

    public function testRemovalAndReadditionKeepStablePriorityOrder()
    {
        $dispatcher = new EventDispatcher();
        $first = new RegistryListener();
        $second = new RegistryListener();
        $high = new RegistryListener();
        $low = new RegistryListener();
        $dispatcher->addListener('event', $first->onEvent(...));
        $dispatcher->addListener('event', $second->onEvent(...));
        $dispatcher->addListener('event', $first->onEvent(...));
        $dispatcher->addListener('event', $high->onEvent(...), \PHP_INT_MAX);
        $dispatcher->addListener('event', $low->onEvent(...), \PHP_INT_MIN);
        $dispatcher->getListeners('event');
        $dispatcher->dispatch(new stdClass(), 'event');
        $dispatcher->removeListener('event', $first->onEvent(...));
        $dispatcher->addListener('event', $first->onEvent(...));

        self::assertSame([$high, $second, $first, $low], array_map(static fn (Closure $listener) => (new ReflectionFunction($listener))->getClosureThis(), $dispatcher->getListeners('event')));
        self::assertSame(0, $dispatcher->getListenerPriority('event', $first->onEvent(...)));
    }

    public function testDeferredRemovalDoesNotRetainItsObject()
    {
        $dispatcher = new EventDispatcher();
        $listener = new RegistryListener();
        $reference = WeakReference::create($listener);
        $dispatcher->addListener('event', [static fn () => new RegistryListener(), 'onEvent']);
        $dispatcher->removeListener('event', [$listener, 'onEvent']);
        unset($listener);

        self::assertNull($reference->get());
        self::assertTrue($dispatcher->hasListeners('event'));
        self::assertCount(1, $dispatcher->getListeners('event'));
    }

    public function testHasListenersWithoutANameUsesSubclassOverrides()
    {
        $dispatcher = new class extends EventDispatcher {
            public array $queries = [];

            public function hasListeners(?string $eventName = null): bool
            {
                if (null === $eventName) {
                    return parent::hasListeners();
                }
                $this->queries[] = $eventName;

                return false;
            }
        };
        $dispatcher->addListener('first', static function () {});
        $dispatcher->addListener('2', static function () {});

        self::assertFalse($dispatcher->hasListeners());
        self::assertSame(['first', '2'], $dispatcher->queries);
    }

    public function testGettingAllListenersKeepsTheEventSnapshot()
    {
        $dispatcher = new EventDispatcher();
        $first = new RegistryListener();
        $second = new RegistryListener();
        $dispatcher->addListener('first', [static function () use ($dispatcher, $first, $second) {
            $dispatcher->addListener('second', [$second, 'onEvent']);

            return $first;
        }, 'onEvent']);

        self::assertSame(['first' => [[$first, 'onEvent']]], $dispatcher->getListeners());
        self::assertSame(['first' => [[$first, 'onEvent']], 'second' => [[$second, 'onEvent']]], $dispatcher->getListeners());
    }

    public function testReturnedArraysDoNotChangeStoredListeners()
    {
        $dispatcher = new EventDispatcher();
        $listener = new RegistryListener();
        $dispatcher->addListener('event', [$listener, 'onEvent']);
        $result = $dispatcher->getListeners();
        $result['event'][0][1] = 'changed';
        $result['event'][] = static function () {};

        self::assertSame(['event' => [[$listener, 'onEvent']]], $dispatcher->getListeners());
    }

    #[DataProvider('nativeOperations')]
    public function testFactoriesUseTheSelectedBackendAndKeepTheirExceptions(string $operation, string $nativeFunction)
    {
        $dispatcher = new EventDispatcher();
        $exception = new RuntimeException('factory');
        $frames = [];
        $factory = static function () use ($exception, &$frames) {
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            throw $exception;
        };
        $dispatcher->addListener('event', [$factory, 'onEvent']);

        try {
            match ($operation) {
                'getListeners' => $dispatcher->getListeners('event'),
                'getListenerPriority' => $dispatcher->getListenerPriority('event', [new RegistryListener(), 'onEvent']),
                'removeListener' => $dispatcher->removeListener('event', [$factory, 'onEvent']),
            };
            self::fail('The factory must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
            self::assertSame(extension_loaded('symfony_rust'), in_array($nativeFunction, $frames, true));
        }
    }

    public static function nativeOperations(): iterable
    {
        yield ['getListeners', 'symfony_rust_get_listeners'];
        yield ['getListenerPriority', 'symfony_rust_get_listener_priority'];
        yield ['removeListener', 'symfony_rust_remove_listener'];
    }

    public function testResolvingAReferencedFactoryHonorsItsPropertyType()
    {
        $dispatcher = new EventDispatcher();
        $holder = new class {
            public Closure $factory;
        };
        $holder->factory = static fn () => new RegistryListener();
        $dispatcher->addListener('event', [&$holder->factory, 'onEvent']);

        $this->expectException(TypeError::class);
        $dispatcher->getListeners('event');
    }

    #[DataProvider('eventKeys')]
    public function testIntrospectionAndRemovalPreserveEventKeys(string $name)
    {
        $dispatcher = new EventDispatcher();
        $listener = new RegistryListener();
        $dispatcher->addListener($name, $listener->onEvent(...), -3);

        self::assertTrue($dispatcher->hasListeners($name));
        self::assertSame(-3, $dispatcher->getListenerPriority($name, $listener->onEvent(...)));
        self::assertCount(1, $dispatcher->getListeners($name));
        $dispatcher->removeListener($name, $listener->onEvent(...));
        self::assertFalse($dispatcher->hasListeners($name));
        self::assertFalse($dispatcher->hasListeners());
        self::assertNull($dispatcher->getListenerPriority($name, $listener->onEvent(...)));
        self::assertSame([], $dispatcher->getListeners());
    }

    public static function eventKeys(): iterable
    {
        foreach (['', "binary\xff\0event", '0', '-1', '-0', '01', (string) \PHP_INT_MIN, (string) \PHP_INT_MAX] as $key) {
            yield [$key];
        }
    }
}

final class RegistryListener
{
    public function onEvent(): void
    {
    }
}
