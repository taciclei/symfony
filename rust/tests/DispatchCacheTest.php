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
use Symfony\Contracts\EventDispatcher\Event;

final class DispatchCacheTest extends TestCase
{
    public function testThePublicMethodPreservesNamedArgumentsAndClassNames()
    {
        $dispatcher = new EventDispatcher();
        $method = new ReflectionMethod($dispatcher, 'dispatch');
        self::assertFalse($method->isInternal());
        self::assertTrue($method->isPublic());
        self::assertFalse($method->isFinal());
        self::assertSame(EventDispatcher::class, $method->getDeclaringClass()->name);
        self::assertSame('object', (string) $method->getReturnType());
        self::assertSame(1, $method->getNumberOfRequiredParameters());
        self::assertCount(2, $method->getParameters());
        [$first, $second] = $method->getParameters();
        self::assertSame('event', $first->name);
        self::assertSame('object', (string) $first->getType());
        self::assertSame('eventName', $second->name);
        self::assertSame('?string', (string) $second->getType());
        self::assertNull($second->getDefaultValue());

        $event = new class {};
        $seen = [];
        $dispatcher->addListener($event::class, static function (...$arguments) use (&$seen) {
            $seen[] = $arguments;
        });
        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame($event, $dispatcher->dispatch(eventName: null, event: $event));
        self::assertSame($event, $dispatcher->dispatch($event, null, 123));
        self::assertSame(array_fill(0, 3, [$event, $event::class, $dispatcher]), $seen);

        try {
            $dispatcher->dispatch(1);
            self::fail('An integer is not an event.');
        } catch (TypeError $e) {
            self::assertStringContainsString('::dispatch(): Argument #1 ($event) must be of type object, int given, called in '.__FILE__.' on line ', $e->getMessage());
        }
    }

    public function testNestedChangesRetainTheOuterSnapshot()
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $nested = new Event();
        $trace = [];
        $last = static function ($event) use (&$trace) {
            $trace[] = ['last', $event];
        };
        $next = static function ($event) use (&$trace) {
            $trace[] = ['next', $event];
        };
        $armed = false;
        $dispatcher->addListener('foo', static function ($event, $name, $dispatcher) use (&$armed, &$trace, $last, $next, $nested) {
            $trace[] = ['first', $event];
            if ($armed) {
                $armed = false;
                $dispatcher->removeListener($name, $last);
                $dispatcher->addListener($name, $next);
                $dispatcher->dispatch($nested, $name);
            }
        });
        $dispatcher->addListener('foo', $last);
        $dispatcher->dispatch($event, 'foo');
        $trace = [];
        $armed = true;
        self::assertSame($event, $dispatcher->dispatch($event, 'foo'));
        self::assertSame([['first', $event], ['first', $nested], ['next', $nested], ['last', $event]], $trace);
        $trace = [];
        $dispatcher->dispatch($event, 'foo');
        self::assertSame([['first', $event], ['next', $event]], $trace);
    }

    public function testPropagationRemainsVirtualAndDoesNotRestartOnException()
    {
        $event = new class extends Event {
            public int $calls = 0;
            public ?Throwable $error = null;

            public function isPropagationStopped(): bool
            {
                if (2 === ++$this->calls && $this->error) {
                    throw $this->error;
                }

                return parent::isPropagationStopped();
            }
        };
        $dispatcher = new EventDispatcher();
        $visits = [];
        foreach ([1, 2, 3] as $i) {
            $dispatcher->addListener('foo', static function () use (&$visits, $i) {
                $visits[] = $i;
            });
        }
        $dispatcher->dispatch($event, 'foo');
        $visits = [];
        $event->calls = 0;
        $event->error = new LogicException('Second check failed.');
        try {
            $dispatcher->dispatch($event, 'foo');
            self::fail('The exception must reach the caller.');
        } catch (LogicException $e) {
            self::assertSame($event->error, $e);
        }
        self::assertSame([1], $visits);
        self::assertSame(2, $event->calls);
        $event->stopPropagation();
        $dispatcher->dispatch($event, 'foo');
        self::assertSame([1], $visits);
        self::assertSame(3, $event->calls);
    }

    public function testSuspendedListSurvivesRemovalAndReleasesItsReceiver()
    {
        $dispatcher = new EventDispatcher();
        $event = new stdClass();
        $dispatcher->addListener('foo', static function () {
            if (Fiber::getCurrent()) {
                Fiber::suspend('entered');
            }
        });
        $calls = new stdClass();
        $calls->count = 0;
        $receiver = new class($calls) {
            public function __construct(private stdClass $calls)
            {
            }

            public function record(): void
            {
                ++$this->calls->count;
            }
        };
        $weak = WeakReference::create($receiver);
        $dispatcher->addListener('foo', [$receiver, 'record']);
        $dispatcher->dispatch($event, 'foo');
        $fiber = new Fiber(static fn () => $dispatcher->dispatch($event, 'foo'));
        self::assertSame('entered', $fiber->start());
        $dispatcher->removeListener('foo', [$receiver, 'record']);
        unset($receiver);
        gc_collect_cycles();
        self::assertNotNull($weak->get());
        self::assertSame($event, $dispatcher->dispatch($event, 'foo'));
        $fiber->resume();
        self::assertSame($event, $fiber->getReturn());
        self::assertSame(2, $calls->count);
        self::assertNull($weak->get());
    }

    public function testLaterReferencesAreDetectedBeforeAnyListenerRuns()
    {
        $dispatcher = new EventDispatcher();
        $first = new stdClass();
        $second = new stdClass();
        $seen = [];
        $dispatcher->addListener('foo', static function () use (&$seen) {
            $seen[] = 'first';
        });
        $dispatcher->addListener('foo', static function (&$event, &$name) use ($second) {
            $event = $second;
            $name = 'changed';
        });
        $dispatcher->addListener('foo', static function ($event, $name) use (&$seen) {
            $seen[] = [$event, $name];
        });

        for ($i = 0; $i < 2; ++$i) {
            $seen = [];
            self::assertSame($first, $dispatcher->dispatch($first, 'foo'));
            self::assertSame(['first', [$second, 'changed']], $seen);
        }
    }

    public function testStoppedFlagIsReadAgainAfterAListenerAndAcrossCalls()
    {
        $dispatcher = new EventDispatcher();
        $event = new Event();
        $actions = [];
        $stop = false;
        $dispatcher->addListener('foo', static function ($event) use (&$actions, &$stop) {
            $actions[] = 'first';
            if ($stop) {
                $event->stopPropagation();
            }
        });
        $dispatcher->addListener('foo', static function () use (&$actions) {
            $actions[] = 'second';
        });
        $dispatcher->dispatch($event, 'foo');
        $stop = true;
        $dispatcher->dispatch($event, 'foo');
        $dispatcher->dispatch($event, 'foo');
        self::assertSame(['first', 'second', 'first'], $actions);
        self::assertSame($event, $dispatcher->dispatch($event, 'foo'));
        self::assertSame(['first', 'second', 'first'], $actions);
    }
}
