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
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

final class ResolvedReferenceListenerTest extends TestCase
{
    public function testReferencesReachTheFollowingListenersOnly()
    {
        $dispatcher = new EventDispatcher();
        $other = new stdClass();
        $seen = [];
        $dispatcher->addListener('event', static function (object &$event, string &$name) use ($other): void {
            $event = $other;
            $name .= '!';
        });
        $dispatcher->addListener('event', static function (object $event, string $name, object $source) use (&$seen): void {
            $seen[] = [$event, $name, $source];
        });

        for ($i = 0; $i < 4; ++$i) {
            $event = new stdClass();
            self::assertSame($event, $dispatcher->dispatch($event, 'event'));
        }
        self::assertSame(array_fill(0, 4, [$other, 'event!', $dispatcher]), $seen);
    }

    public function testPropagationIsCheckedOnTheReplacedEvent()
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->addListener(Event::class, static function (Event &$event): void {
            $event = new Event();
            $event->stopPropagation();
        });
        $dispatcher->addListener(Event::class, static function () use (&$calls): void { ++$calls; });

        for ($i = 0; $i < 3; ++$i) {
            self::assertFalse($dispatcher->dispatch(new Event())->isPropagationStopped());
        }
        self::assertSame(0, $calls);
    }

    public function testAnExceptionIsThrownOnce()
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->addListener('event', static function (object &$event) use (&$calls): void {
            if (++$calls > 1) {
                throw new LogicException('call '.$calls);
            }
        });
        $dispatcher->dispatch(new stdClass(), 'event');

        foreach ([2, 3] as $call) {
            try {
                $dispatcher->dispatch(new stdClass(), 'event');
                self::fail('The exception was lost.');
            } catch (LogicException $e) {
                self::assertSame('call '.$call, $e->getMessage());
            }
        }
        self::assertSame(3, $calls);
    }

    public function testScopedListenersRunInOrderAndPassTheScope()
    {
        $inner = new EventDispatcher();
        $scoped = new ScopedEventDispatcher($inner);
        $seen = [];
        $inner->addListener('event', static function (object $event, string $name, object $source) use (&$seen): void { $seen[] = ['inner', $name, $source]; }, 1);
        $scoped->addListener('event', static function (object &$event, string $name, object $source) use (&$seen): void { $seen[] = ['scoped', $name, $source]; $event = new stdClass(); });
        $event = new Event();

        self::assertSame($event, $scoped->dispatch($event, 'event'));
        self::assertSame([['inner', 'event', $scoped], ['scoped', 'event', $scoped]], $seen);
        $event->stopPropagation();
        self::assertSame($event, $scoped->dispatch($event, 'event'));
        self::assertCount(2, $seen);
        self::assertSame($event, $scoped->dispatch($event, 'other'));
    }
}
