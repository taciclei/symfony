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
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

final class CompiledRepeatedDispatchTest extends TestCase
{
    /** @var list<string> */
    private array $log = [];

    #[DataProvider('provideSizes')]
    public function testEveryListenerRunsInOrder(int $count)
    {
        $dispatcher = $this->dispatcher(array_fill(0, $count, fn ($event, $name, $dispatcher) => $this->log[] = $name.get_debug_type($dispatcher)));
        foreach ([new Event(), new stdClass(), new Event(), new stdClass()] as $event) {
            $this->log = [];
            self::assertSame($event, $dispatcher->dispatch($event, 'item'));
            self::assertSame(array_fill(0, $count, 'item'.CompiledEventDispatcher::class), $this->log);
        }
    }

    #[DataProvider('provideSizes')]
    public function testAStoppedEventRunsTheSameListenersEachTime(int $count)
    {
        $listeners = array_fill(0, $count, fn () => $this->log[] = 'next');
        array_unshift($listeners, fn () => $this->log[] = 'first', static fn (object $event) => $event instanceof Event && $event->stopPropagation());
        $dispatcher = $this->dispatcher($listeners);
        for ($i = 0; $i < 4; ++$i) {
            $this->log = [];
            $dispatcher->dispatch(new Event(), 'item');
            self::assertSame(['first'], $this->log);
        }
        $dispatcher->dispatch(new stdClass(), 'item');
        self::assertCount($count + 2, $this->log);
    }

    public static function provideSizes(): iterable
    {
        foreach ([1, 2, 5, 40] as $size) {
            yield [$size];
        }
    }

    public function testANestedStopKeepsTheListOfTheOuterDispatch()
    {
        $depth = 0;
        $dispatcher = $this->dispatcher([
            function (object $event, string $name, object $dispatcher) use (&$depth) {
                $this->log[] = 'nest';
                if (1 === ++$depth) {
                    $dispatcher->dispatch(new Event(), $name);
                }
            },
            static fn (object $event) => $event instanceof Event && $event->stopPropagation(),
            'magic',
            fn () => $this->log[] = 'last',
        ]);
        $dispatcher->dispatch(new stdClass(), 'item');
        self::assertSame(['nest', 'nest', 'magic', 'last'], $this->log);
        $this->log = [];
        $dispatcher->dispatch(new stdClass(), 'item');
        self::assertSame(['nest', 'magic', 'last'], $this->log);
    }

    public function testACustomCheckRunsBeforeEachListener()
    {
        $dispatcher = $this->dispatcher(array_fill(0, 3, fn () => $this->log[] = 'run'));
        $event = new class($this->log) extends Event {
            public function __construct(private array &$log)
            {
            }

            public function isPropagationStopped(): bool
            {
                $this->log[] = 'check';

                return false;
            }
        };
        for ($i = 0; $i < 3; ++$i) {
            $this->log = [];
            $dispatcher->dispatch($event, 'item');
            self::assertSame(['check', 'run', 'check', 'run', 'check', 'run'], $this->log);
        }
    }

    public function testAnArgumentByReferenceIsReplaced()
    {
        $dispatcher = $this->dispatcher(['replace', fn (object $event) => $this->log[] = $event::class]);
        // The first call goes through a wrapper with its own arguments.
        foreach ([stdClass::class, ArrayObject::class, ArrayObject::class] as $class) {
            self::assertInstanceOf($class, $dispatcher->dispatch(new stdClass(), 'item'));
        }
        self::assertSame([stdClass::class, ArrayObject::class, ArrayObject::class], $this->log);
    }

    private function dispatcher(array $listeners): CompiledEventDispatcher
    {
        $services = $rows = [];
        foreach ($listeners as $id => $listener) {
            $services['s'.$id] = new CompiledRepeatedListener($listener, $this->log);
            $rows[] = ['s'.$id, is_string($listener) ? $listener : 'run'];
        }

        return new CompiledEventDispatcher(['item' => [$rows]], new class($services) implements ContainerInterface {
            public function __construct(private array $services)
            {
            }

            public function get(string $id): mixed
            {
                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        });
    }
}

final class CompiledRepeatedListener
{
    public function __construct(private Closure|string $listener, private array &$log)
    {
    }

    public function run(object $event, string $name, object $dispatcher): void
    {
        ($this->listener)($event, $name, $dispatcher);
    }

    public function replace(object &$event): void
    {
        $event = new ArrayObject();
    }

    public function __call(string $name, array $arguments): void
    {
        $this->log[] = $name;
    }
}
