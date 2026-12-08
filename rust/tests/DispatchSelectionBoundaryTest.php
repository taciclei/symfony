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

final class DispatchSelectionBoundaryTest extends TestCase
{
    public function testDispatchSelectsVirtualListenersThroughTheSelectedBackend()
    {
        $dispatcher = new class extends EventDispatcher {
            public array $calls = [];
            public array $frames = [];

            public function getListeners(?string $eventName = null): array
            {
                $this->calls[] = ['get', $eventName];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return [static function () { throw new LogicException('The protected override owns invocation.'); }];
            }

            protected function callListeners(iterable $listeners, string $eventName, object $event): void
            {
                $this->calls[] = ['call', $eventName, $event];
            }
        };
        $event = new stdClass();

        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame([['get', stdClass::class], ['call', stdClass::class, $event]], $dispatcher->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_dispatch', $dispatcher->frames, true));
    }

    public function testEmptyVirtualListenersDoNotInvokeTheProtectedHook()
    {
        $dispatcher = new class extends EventDispatcher {
            public function getListeners(?string $eventName = null): array
            {
                return [];
            }

            protected function callListeners(iterable $listeners, string $eventName, object $event): void
            {
                throw new LogicException('Empty listeners must not reach the protected hook.');
            }
        };
        $event = new stdClass();

        self::assertSame($event, $dispatcher->dispatch($event, 'empty'));
    }

    public function testListenerLookupExceptionsPreserveIdentity()
    {
        $exception = new RuntimeException('Lookup failed.');
        $dispatcher = new class($exception) extends EventDispatcher {
            public function __construct(private RuntimeException $exception)
            {
                parent::__construct();
            }

            public function getListeners(?string $eventName = null): array
            {
                throw $this->exception;
            }
        };
        try {
            $dispatcher->dispatch(new stdClass());
            self::fail('Listener lookup must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testOptimizedCacheDoesNotKeepRemovedListenersAlive()
    {
        $dispatcher = new EventDispatcher();
        $listener = new class($dispatcher) {
            public function __construct(private EventDispatcher $dispatcher)
            {
            }

            public function __invoke(): void
            {
                $this->dispatcher->removeListener('event', $this);
            }
        };
        $reference = WeakReference::create($listener);
        $dispatcher->addListener('event', $listener);
        unset($listener);
        $event = new stdClass();
        self::assertSame($event, $dispatcher->dispatch($event, 'event'));
        self::assertNull($reference->get());
        self::assertFalse($dispatcher->hasListeners());
    }
}
