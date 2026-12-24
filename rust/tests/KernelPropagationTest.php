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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Contracts\EventDispatcher\Event;

final class KernelPropagationTest extends TestCase
{
    public function testAlternatingEventsAlwaysReadTheCurrentFlag()
    {
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener('cycle', static function ($event) use (&$seen) {
            $seen[] = $event;
        });

        foreach ([false, true, false] as $stopped) {
            $batch = self::events($dispatcher);
            $expected = [];
            foreach ($batch as $event) {
                if ($stopped && $event instanceof Event) {
                    $event->stopPropagation();
                } else {
                    $expected[] = $event;
                }
                self::assertSame($event, $dispatcher->dispatch($event, 'cycle'));
            }
            self::assertSame($expected, $seen);
            $seen = [];
        }
    }

    public function testSuspendedDispatchKeepsItsOwnPropagationMethod()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('other', static fn () => null);
        $dispatcher->addListener('outer', static function () {
            Fiber::suspend('paused');
        });
        $dispatcher->addListener('outer', static function () {
            self::fail('Propagation stopped while the first listener was suspended.');
        });
        $event = new class implements StoppableEventInterface {
            public bool $stopped = false;
            public int $calls = 0;

            public function isPropagationStopped(): bool
            {
                ++$this->calls;

                return $this->stopped;
            }
        };

        for ($i = 0; $i < 3; ++$i) {
            $event->stopped = false;
            $fiber = new Fiber(static fn () => $dispatcher->dispatch($event, 'outer'));
            self::assertSame('paused', $fiber->start());
            foreach (self::events($dispatcher) as $other) {
                $dispatcher->dispatch($other, 'other');
            }
            $event->stopped = true;
            $fiber->resume();
            self::assertSame($event, $fiber->getReturn());
            self::assertSame(2 * ($i + 1), $event->calls);
        }
    }

    public function testNestedDispatchCannotSuppressAVirtualGetterException()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('other', static fn () => null);
        $dispatcher->addListener('outer', static function () use ($dispatcher) {
            foreach (self::events($dispatcher) as $other) {
                $dispatcher->dispatch($other, 'other');
            }
        });
        $dispatcher->addListener('outer', static function () {
            self::fail('The second propagation check must throw.');
        });
        $event = new class extends Event {
            private int $calls = 0;

            public function isPropagationStopped(): bool
            {
                if (++$this->calls % 2) {
                    return false;
                }

                throw new LogicException('second check');
            }
        };

        for ($i = 0; $i < 3; ++$i) {
            try {
                $dispatcher->dispatch($event, 'outer');
                self::fail('Expected the getter to throw.');
            } catch (LogicException $e) {
                self::assertSame('second check', $e->getMessage());
            }
        }
        $ref = WeakReference::create($event);
        unset($e, $event);
        gc_collect_cycles();
        self::assertNull($ref->get());
    }

    private static function events(EventDispatcher $dispatcher): array
    {
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $controller = static fn () => new Response();
        $request = new Request();
        $response = new Response();

        return [
            new RequestEvent($kernel, $request, 1),
            new ControllerEvent($kernel, $controller, $request, 1),
            new ControllerArgumentsEvent($kernel, $controller, [], $request, 1),
            new ResponseEvent($kernel, $request, 1, $response),
            new FinishRequestEvent($kernel, $request, 1),
            new TerminateEvent($kernel, $request, $response),
            new ExceptionEvent($kernel, $request, 1, new Exception()),
            new GenericEvent(),
            new Event(),
            new stdClass(),
        ];
    }
}
