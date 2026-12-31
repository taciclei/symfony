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

final class CompiledShutdownTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];
    private CompiledEventDispatcher $dispatcher;

    /**
     * @param array<string, list<string>>       $events  Listeners as "service.label"
     * @param array<string, Closure(self): void> $actions What a label does on its first call
     */
    private function dispatcher(array $events, array $actions): CompiledEventDispatcher
    {
        $locator = new class(function (string $line): void { $this->calls[] = $line; }, function (string $label) use (&$actions): void {
            $action = $actions[$label] ?? null;
            unset($actions[$label]);
            $action?->__invoke($this);
        }) implements ContainerInterface {
            public function __construct(private Closure $log, private Closure $act)
            {
            }

            public function get(string $id): object
            {
                ($this->log)('get '.$id);

                return new class($id, $this->log, $this->act) {
                    public function __construct(private string $id, private Closure $log, private Closure $act)
                    {
                    }

                    public function first(): void
                    {
                        $this->run('first');
                    }

                    public function second(): void
                    {
                        $this->run('second');
                    }

                    public function third(): void
                    {
                        $this->run('third');
                    }

                    private function run(string $label): void
                    {
                        ($this->log)($this->id.'.'.$label);
                        ($this->act)($label);
                    }
                };
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $map = array_map(static fn (array $listeners) => [array_map(static fn (string $listener) => explode('.', $listener), $listeners)], $events);

        return $this->dispatcher = new CompiledEventDispatcher($map, $locator);
    }

    /** @return list<string> */
    private function calls(string $event): array
    {
        $this->calls = [];
        $this->dispatcher->dispatch(new stdClass(), $event);

        return $this->calls;
    }

    public function testNestedShutdownIsSeenWhenTheServiceWasFetchedAgain()
    {
        $this->dispatcher(['outer' => ['a.first', 'a.second'], 'inner' => ['b.third', 'a.second']], [
            'first' => static function (self $test): void { $test->dispatcher->dispatch(new stdClass(), 'inner'); },
            'third' => static function (self $test): void { $test->dispatcher->shutdown(); },
        ]);

        self::assertSame(['get a', 'a.first', 'get b', 'b.third', 'get a', 'a.second', 'a.second'], $this->calls('outer'));
        // Only the listeners that ran after shutdown() were stored.
        self::assertSame(['a.second'], $this->calls('outer'));
        self::assertSame(['a.second'], $this->calls('inner'));
    }

    public function testNestedDispatchOfTheSameEventKeepsTheResolvedListeners()
    {
        $this->dispatcher(['event' => ['a.first', 'b.second', 'a.third']], [
            'second' => static function (self $test): void { $test->dispatcher->dispatch(new stdClass(), 'event'); },
            'first' => static function (): void {},
        ]);

        self::assertSame(['get a', 'a.first', 'get b', 'b.second', 'a.first', 'b.second', 'a.third', 'a.third'], $this->calls('event'));
        self::assertSame(['a.first', 'b.second', 'a.third'], $this->calls('event'));
    }

    public function testShutdownInANestedDispatchDoesNotFetchAResolvedListenerAgain()
    {
        $count = 0;
        $second = static function (self $test) use (&$count): void {
            ++$count;
            $test->dispatcher->dispatch(new stdClass(), 'event');
        };
        $this->dispatcher(['event' => ['b.first', 'a.second', 'a.third']], ['second' => $second, 'first' => static function (): void {}]);
        self::assertSame(['get b', 'b.first', 'get a', 'a.second', 'b.first', 'a.second', 'a.third', 'a.third'], $this->calls('event'));

        $depth = 0;
        $this->dispatcher(['event' => ['b.first', 'a.second', 'a.third'], 'end' => ['b.first']], ['second' => static function (self $test) use (&$depth): void {
            ++$depth;
            $test->dispatcher->dispatch(new class implements Psr\EventDispatcher\StoppableEventInterface {
                public int $checks = 0;

                public function isPropagationStopped(): bool
                {
                    return 3 === ++$this->checks;
                }
            }, 'event');
            $test->dispatcher->shutdown();
        }]);
        self::assertSame(['get b', 'b.first', 'get a', 'a.second', 'b.first', 'a.second', 'get a', 'a.third'], $this->calls('event'));
        self::assertSame(['a.third'], $this->calls('event'));
        self::assertSame(1, $count);
        self::assertSame(1, $depth);
    }

    public function testShutdownInTheFirstListener()
    {
        $this->dispatcher(['event' => ['a.first', 'a.second', 'b.third']], ['first' => static function (self $test): void { $test->dispatcher->shutdown(); }]);

        self::assertSame(['get a', 'a.first', 'get a', 'a.second', 'get b', 'b.third'], $this->calls('event'));
        self::assertSame(['a.second', 'b.third'], $this->calls('event'));
        $this->dispatcher->shutdown();
        self::assertSame(['get a', 'a.first', 'a.second', 'get b', 'b.third'], $this->calls('event'));
    }

    public function testFibersCanEndTheirDispatchInAnyOrder()
    {
        $wait = static function (): void { Fiber::suspend(); };
        $this->dispatcher(['one' => ['a.first', 'b.third'], 'two' => ['a.second', 'b.third']], ['first' => $wait, 'second' => $wait]);
        $one = new Fiber(fn () => $this->dispatcher->dispatch(new stdClass(), 'one'));
        $two = new Fiber(fn () => $this->dispatcher->dispatch(new stdClass(), 'two'));
        $one->start();
        $two->start();
        $one->resume();
        $two->resume();

        self::assertSame(['get a', 'a.first', 'a.second', 'get b', 'b.third', 'b.third'], $this->calls);
        self::assertSame(['a.first', 'b.third'], $this->calls('one'));
        self::assertSame(['a.second', 'b.third'], $this->calls('two'));
    }
}
