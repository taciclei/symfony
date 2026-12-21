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
use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Contracts\EventDispatcher\Event;

final class KernelEventReuseTest extends TestCase
{
    public function testTheStoppedFlagBelongsToTheCurrentObject()
    {
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener('cycle', static function ($event) use (&$seen) {
            $seen[] = $event;
        });

        foreach ([false, false, true, false, true] as $stopped) {
            $events = [new Event(), new GenericEvent(), new stdClass()];
            foreach ($events as $event) {
                if ($stopped && $event instanceof Event) {
                    $event->stopPropagation();
                }
                $dispatcher->dispatch($event, 'cycle');
            }
            self::assertSame($stopped ? [$events[2]] : $events, $seen);
            $seen = [];
        }
    }

    public function testEachVirtualCheckRunsEvenWhenTheClassIsAlreadyKnown()
    {
        $dispatcher = new EventDispatcher();
        $event = new class implements StoppableEventInterface {
            public int $calls = 0;

            public function isPropagationStopped(): bool
            {
                return 0 === ++$this->calls % 2;
            }
        };
        $count = 0;
        $listener = static function ($value) use (&$count) {
            if ($value instanceof StoppableEventInterface) {
                ++$count;
            }
        };
        $dispatcher->addListener('cycle', $listener);
        $dispatcher->addListener('cycle', $listener);

        for ($i = 1; $i <= 5; ++$i) {
            $dispatcher->dispatch($event, 'cycle');
            $dispatcher->dispatch(new stdClass(), 'cycle');
            self::assertSame(2 * $i, $event->calls);
            self::assertSame($i, $count);
        }
    }
}
