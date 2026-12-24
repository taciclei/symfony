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
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ListenerReadsTest extends TestCase
{
    public function testNamedReadsKeepThePublicContract()
    {
        $dispatcher = new EventDispatcher();
        $native = extension_loaded('symfony_rust') && !ini_get('opcache.preload');
        foreach (['getListeners' => 'array', 'hasListeners' => 'bool'] as $name => $return) {
            $method = new ReflectionMethod($dispatcher, $name);
            self::assertSame($native, $method->isInternal());
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame(EventDispatcher::class, $method->getDeclaringClass()->name);
            self::assertSame($return, (string) $method->getReturnType());
            self::assertCount(1, $method->getParameters());
            $event = $method->getParameters()[0];
            self::assertSame('eventName', $event->name);
            self::assertSame('?string', (string) $event->getType());
            self::assertNull($event->getDefaultValue());
            self::assertSame($dispatcher->$name(), $dispatcher->$name(eventName: null));
            self::assertSame($dispatcher->$name('missing'), $dispatcher->$name('missing', 1));
        }
    }

    public function testStrictReadersReportTheOriginalMethodAndArgument()
    {
        $dispatcher = new EventDispatcher();
        foreach (['getListeners', 'hasListeners'] as $name) {
            try {
                // Only this caller is strict. The other cases retain normal weak coercion.
                eval('declare(strict_types=1); $dispatcher->$name(42);');
                self::fail('A strict call should reject an integer.');
            } catch (TypeError $error) {
                self::assertStringContainsString(EventDispatcher::class."::$name(): Argument #1 (\$eventName) must be of type ?string, int given, called in ".__FILE__, $error->getMessage());
            }
        }
    }

    public function testSnapshotsRemainIndependentAcrossChanges()
    {
        $dispatcher = new EventDispatcher();
        $first = static fn () => 1;
        $second = static fn () => 2;
        foreach (['42', '042', '-1', '', "event\0x"] as $name) {
            self::assertFalse($dispatcher->hasListeners($name));
            self::assertSame([], $dispatcher->getListeners($name));
            $dispatcher->addListener($name, $first);
            $dispatcher->addListener($name, $second, 4);
            self::assertTrue($dispatcher->hasListeners(eventName: $name));
            self::assertSame([$second, $first], $dispatcher->getListeners($name));
            $snapshot = $dispatcher->getListeners(eventName: $name);
            unset($snapshot[0]);
            self::assertSame([$second, $first], $dispatcher->getListeners($name));
            $dispatcher->removeListener($name, $second);
            self::assertSame([$first], $dispatcher->getListeners($name));
            $dispatcher->removeListener($name, $first);
            self::assertFalse($dispatcher->hasListeners($name));
            self::assertSame([], $dispatcher->getListeners($name));
        }
        self::assertFalse($dispatcher->hasListeners());
        self::assertSame([], $dispatcher->getListeners());
    }

    public function testDeferredRemovalsRunTheFactoryOnlyOnTheFirstRead()
    {
        $service = new class {
            public function handle(): void
            {
            }
        };
        foreach (['hasListeners', 'getListeners'] as $method) {
            $dispatcher = new EventDispatcher();
            $calls = 0;
            $dispatcher->addListener('foo', [static function () use (&$calls, $service) {
                ++$calls;

                return $service;
            }, 'handle']);
            self::assertTrue($dispatcher->hasListeners('foo'));
            $dispatcher->removeListener('foo', [$service, 'handle']);
            self::assertSame(0, $calls);
            self::assertSame('hasListeners' === $method ? false : [], $dispatcher->$method('foo'));
            self::assertSame([], $dispatcher->getListeners('foo'));
            self::assertFalse($dispatcher->hasListeners('foo'));
            self::assertSame(1, $calls);
        }
    }

    public function testPrivateMethodsInChildrenCannotInterceptScopedReads()
    {
        $dispatcher = new class extends EventDispatcher {
            private array $listeners = [];
            public array $reads = [];

            public function hasListeners(?string $eventName = null): bool
            {
                $this->reads[] = $eventName;

                return parent::hasListeners($eventName);
            }

            private function hasListenersScoped(): never
            {
                throw new LogicException();
            }

            private function getListenersScoped(): never
            {
                throw new LogicException();
            }
        };
        $listener = static fn () => 1;
        $dispatcher->addListener('foo', $listener);
        self::assertTrue($dispatcher->hasListeners());
        self::assertSame([null, 'foo'], $dispatcher->reads);
        self::assertSame(['foo' => [$listener]], $dispatcher->getListeners());
        self::assertSame([$listener], $dispatcher->getListeners('foo'));
    }

    public function testLazyDispatchersAreInitializedOnce()
    {
        $class = new ReflectionClass(EventDispatcher::class);
        $listener = static fn () => 1;
        foreach (['hasListeners', 'getListeners'] as $method) {
            $calls = 0;
            $dispatcher = $class->newLazyGhost(static function (EventDispatcher $dispatcher) use (&$calls, $listener) {
                ++$calls;
                $dispatcher->__construct();
                $dispatcher->addListener('lazy', $listener);
            });
            self::assertSame('hasListeners' === $method ? true : [$listener], $dispatcher->$method('lazy'));
            self::assertSame([$listener], $dispatcher->getListeners('lazy'));
            self::assertSame(1, $calls);
        }
    }
}
