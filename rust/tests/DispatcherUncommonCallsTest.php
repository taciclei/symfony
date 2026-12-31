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
use Symfony\Component\EventDispatcher\GenericEvent;

final class DispatcherUncommonCallsTest extends TestCase
{
    public function testReadsWithoutANameKeepTheVirtualCalls()
    {
        $names = [];
        $dispatcher = new class($names) extends EventDispatcher {
            public function __construct(private array &$names)
            {
                parent::__construct();
            }

            public function hasListeners(?string $eventName = null): bool
            {
                $this->names[] = $eventName;

                return parent::hasListeners($eventName);
            }
        };
        self::assertFalse($dispatcher->hasListeners());
        $dispatcher->addListener('first', 'strlen');
        $dispatcher->removeListener('first', 'strlen');
        $dispatcher->addListener('second', 'strlen');
        self::assertTrue($dispatcher->hasListeners());
        self::assertSame([null, null, 'first', 'second'], $names);

        $plain = new EventDispatcher();
        self::assertFalse($plain->hasListeners());
        self::assertSame([], $plain->getListeners());
        $plain->addListener('event', 'strlen', 2);
        self::assertTrue($plain->hasListeners());
        self::assertSame(['event' => ['strlen']], $plain->getListeners());
    }

    public function testPrioritiesOfArraysResolveLazyListenersInOrder()
    {
        $calls = 0;
        $listener = new class {
            public function on(): void
            {
            }

            public function off(): void
            {
            }
        };
        $dispatcher = new class extends EventDispatcher {};
        $dispatcher->addListener('event', [$listener, 'off'], 5);
        self::assertNull($dispatcher->getListenerPriority('event', [$listener, 'on']));
        $dispatcher->addListener('event', [static function () use ($listener, &$calls) {
            ++$calls;

            return $listener;
        }, 'on'], 3);
        self::assertSame(5, $dispatcher->getListenerPriority('event', [$listener, 'off']));
        self::assertSame(0, $calls);
        self::assertSame(3, $dispatcher->getListenerPriority('event', [$listener, 'on']));
        self::assertSame(3, $dispatcher->getListenerPriority('event', [$listener, 'on']));
        self::assertSame(1, $calls);
        self::assertNull($dispatcher->getListenerPriority('absent', [$listener, 'on']));
    }

    public function testAFailedEventRunsAgain()
    {
        $listener = new class {
            public array $calls = [];

            public function before(): void
            {
                $this->calls[] = 'before';
            }

            public function fail(): void
            {
                $this->calls[] = 'fail';

                throw new LogicException('Expected.');
            }

            public function after(): void
            {
                $this->calls[] = 'after';
            }
        };
        $locator = new class($listener) implements ContainerInterface {
            public int $reads = 0;

            public function __construct(private object $listener)
            {
            }

            public function get(string $id): object
            {
                ++$this->reads;

                return $this->listener;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['a', 'before'], ['b', 'fail'], ['c', 'after']]]], $locator);
        for ($i = 0; $i < 4; ++$i) {
            try {
                $dispatcher->dispatch(new stdClass(), 'event');
                self::fail('The listener must fail.');
            } catch (LogicException $exception) {
                self::assertSame('Expected.', $exception->getMessage());
            }
        }
        self::assertSame(array_merge(...array_fill(0, 4, ['before', 'fail'])), $listener->calls);
        self::assertSame(2, $locator->reads);
        self::assertTrue($dispatcher->hasListeners('event'));
        self::assertCount(3, $dispatcher->getListeners('event'));
    }

    public function testStoppedAndUnknownEventsLeaveTheListeners()
    {
        $locator = $this->createStub(ContainerInterface::class);
        $dispatcher = new CompiledEventDispatcher(['event' => [0 => [['a', 'on']]]], $locator);
        $event = new GenericEvent();
        $event->stopPropagation();
        self::assertSame($event, $dispatcher->dispatch($event, 'event'));
        self::assertSame($event, $dispatcher->dispatch($event, 'unknown'));
        self::assertFalse($dispatcher->hasListeners('unknown'));
        self::assertTrue($dispatcher->hasListeners());
    }
}
