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
use Symfony\Contracts\EventDispatcher\Event;

final class RepeatedListenerTest extends TestCase
{
    #[DataProvider('provideWidths')]
    public function testEachRegistrationRetainsItsArgumentsAndPosition(int $width)
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $actual = $expected = [];
        $make = static function (string $tag) use (&$actual, $dispatcher, $event) {
            return static function (...$arguments) use ($tag, &$actual, $dispatcher, $event) {
                if ([$event, '42', $dispatcher] !== $arguments) {
                    throw new LogicException('Unexpected listener arguments.');
                }
                $actual[] = $tag;
            };
        };
        $listeners = [$make('A'), $make('B')];
        for ($i = 0; $i < $width; ++$i) {
            $id = intdiv($i, 3) % 2;
            $dispatcher->addListener('42', $listeners[$id]);
            $expected[] = $id ? 'B' : 'A';
        }

        for ($i = 0; $i < 3; ++$i) {
            $actual = [];
            self::assertSame($event, $dispatcher->dispatch($event, '42'));
            self::assertSame($expected, $actual);
        }
    }

    public static function provideWidths(): iterable
    {
        foreach ([1, 16, 32, 33, 96, 4096, 4097] as $width) {
            yield [$width];
        }
    }

    public function testRepeatedMethodClosuresKeepTheirReceivers()
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $first = new class {
            public function append(stdClass $event): void
            {
                $event->seen[] = $this;
            }
        };
        $second = clone $first;
        $a = $first->append(...);
        $b = $second->append(...);
        foreach ([$a, $a, $b, $a, $b, $b] as $listener) {
            $dispatcher->addListener('item', $listener);
        }

        $dispatcher->dispatch($event, 'item');
        $event->seen = [];
        $dispatcher->dispatch($event, 'item');
        self::assertSame([$first, $first, $second, $first, $second, $second], $event->seen);
    }

    public function testPropagationIsCheckedInsideEveryRun()
    {
        $dispatcher = new EventDispatcher();
        $seen = 0;
        $stop = 0;
        $listener = static function (Event $event) use (&$seen, &$stop) {
            if (++$seen === $stop) {
                $event->stopPropagation();
            }
        };
        for ($i = 0; $i < 64; ++$i) {
            $dispatcher->addListener('item', $listener);
        }
        foreach ([0, 1, 32, 33, 63, 64, 0] as $stop) {
            $seen = 0;
            $event = new Event();
            self::assertSame($event, $dispatcher->dispatch($event, 'item'));
            self::assertSame($stop ?: 64, $seen);
            self::assertSame((bool) $stop, $event->isPropagationStopped());
        }
    }

    public function testExceptionInALongRunIsNeverReplayed()
    {
        $dispatcher = new EventDispatcher();
        $error = new LogicException('Stopped in the listener.');
        $calls = 0;
        $fail = false;
        $listener = static function () use (&$calls, &$fail, $error) {
            if (33 === ++$calls && $fail) {
                throw $error;
            }
        };
        for ($i = 0; $i < 40; ++$i) {
            $dispatcher->addListener('item', $listener);
        }
        $dispatcher->dispatch(new stdClass(), 'item');
        $calls = 0;
        $fail = true;
        try {
            $dispatcher->dispatch(new stdClass(), 'item');
            self::fail('Expected listener failure.');
        } catch (LogicException $exception) {
            self::assertSame($error, $exception);
        }
        self::assertSame(33, $calls);
        $fail = false;
        $dispatcher->dispatch(new stdClass(), 'item');
        self::assertSame(73, $calls);
    }

    public function testSuspendedDispatchRetainsTheOriginalLongList()
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $seen = [];
        $listeners = [];
        for ($i = 0; $i < 40; ++$i) {
            $listener = static function () use (&$seen, $i) {
                $seen[] = $i;
                if (16 === $i && Fiber::getCurrent()) {
                    Fiber::suspend($i);
                }
            };
            $listeners[] = $listener;
            $dispatcher->addListener('item', $listener);
        }
        $dispatcher->dispatch($event, 'item');
        $seen = [];
        $fiber = new Fiber(static fn () => $dispatcher->dispatch($event, 'item'));
        self::assertSame(16, $fiber->start());
        $weak = WeakReference::create($listeners[39]);
        $dispatcher->removeListener('item', $listeners[39]);
        unset($listeners, $listener);
        self::assertNotNull($weak->get());
        $dispatcher->dispatch($event, 'item');
        $fiber->resume();
        self::assertSame($event, $fiber->getReturn());
        self::assertSame([...range(0, 16), ...range(0, 38), ...range(17, 39)], $seen);
        self::assertNull($weak->get());
    }

    public function testALateReferenceCausesOneScopedTraversal()
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $replacement = new stdClass();
        $prefix = 0;
        $listener = static function () use (&$prefix) {
            ++$prefix;
        };
        for ($i = 0; $i < 40; ++$i) {
            $dispatcher->addListener('foo', $listener);
        }
        $dispatcher->addListener('foo', static function (&$item, &$name) use ($replacement) {
            $item = $replacement;
            $name = 'bar';
        });
        $dispatcher->addListener('foo', static function ($item, $name) use (&$last) {
            $last = [$item, $name];
        });

        for ($i = 0; $i < 2; ++$i) {
            $prefix = 0;
            $last = null;
            self::assertSame($event, $dispatcher->dispatch($event, 'foo'));
            self::assertSame(40, $prefix);
            self::assertSame([$replacement, 'bar'], $last);
        }
    }

    public function testReturnValueIsReleasedBeforeTheNextRepetition()
    {
        $dispatcher = new EventDispatcher();
        $error = new LogicException('Failed to release the result.');
        $released = new ArrayObject();
        $listener = static function (stdClass $event) use ($released, $error) {
            $failure = $event->fail ? $error : null;

            return new class($released, $failure) {
                public function __construct(private ArrayObject $released, private ?LogicException $error)
                {
                }

                public function __destruct()
                {
                    $this->released[] = 1;
                    if ($this->error && 17 === $this->released->count()) {
                        throw $this->error;
                    }
                }
            };
        };
        for ($i = 0; $i < 35; ++$i) {
            $dispatcher->addListener('item', $listener);
        }
        $dispatcher->dispatch((object) ['fail' => false], 'item');
        self::assertCount(35, $released);
        $released->exchangeArray([]);
        try {
            $dispatcher->dispatch((object) ['fail' => true], 'item');
            self::fail('Expected the destructor to throw.');
        } catch (LogicException $exception) {
            self::assertSame($error, $exception);
        }
        self::assertCount(17, $released);
    }
}
