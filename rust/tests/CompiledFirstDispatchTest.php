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

final class CompiledFirstDispatchTest extends TestCase
{
    /** @var list<string> */
    public array $log = [];

    public function testServicesAreFetchedJustBeforeTheirListener()
    {
        $dispatcher = $this->dispatcher(['one:first', 'two:second', 'one:second']);
        $dispatcher->dispatch(new Event(), 'item');
        self::assertSame(['get one', 'one first', 'get two', 'two second', 'one second'], $this->log);
        $this->log = [];
        $dispatcher->dispatch(new Event(), 'item');
        self::assertSame(['one first', 'two second', 'one second'], $this->log);
    }

    public function testAStoppedEventLeavesTheOtherListenersReady()
    {
        $dispatcher = $this->dispatcher(['one:first', 'one:stop', 'two:second']);
        $dispatcher->dispatch(new Event(), 'item');
        self::assertSame(['get one', 'one first', 'one stop'], $this->log);
        $this->log = [];
        $dispatcher->dispatch(new stdClass(), 'item');
        self::assertSame(['one first', 'one stop', 'get two', 'two second'], $this->log);
    }

    public function testAnExceptionLeavesTheOtherListenersReady()
    {
        $dispatcher = $this->dispatcher(['one:first', 'one:fail', 'two:second']);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $dispatcher->dispatch(new Event(), 'item');
                self::fail('The listener must fail.');
            } catch (LogicException $e) {
                self::assertSame('one failed', $e->getMessage());
            }
        }
        self::assertSame(['get one', 'one first', 'one fail', 'one first', 'one fail'], $this->log);
    }

    #[DataProvider('failures')]
    public function testUnusualMethodsKeepThePhpErrors(string $listener, string $class, string $message)
    {
        $dispatcher = $this->dispatcher(['one:first', $listener, 'two:second']);
        try {
            $dispatcher->dispatch(new Event(), 'item');
            self::fail('The dispatch must fail.');
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e);
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame(['get one', 'one first'], array_slice($this->log, 0, 2));
        self::assertNotContains('two second', $this->log);
    }

    public static function failures(): iterable
    {
        yield 'missing method' => ['one:missing', Error::class, 'Call to undefined method CompiledFirstListener::missing()'];
        yield 'private method' => ['one:hidden', Error::class, 'Call to private method CompiledFirstListener::hidden() from scope Symfony\Component\EventDispatcher\CompiledEventDispatcher'];
        yield 'null service' => ['null:first', Error::class, 'Call to a member function first() on null'];
        yield 'too few arguments' => ['one:four', ArgumentCountError::class, 'Too few arguments to function CompiledFirstListener::four(), 3 passed'];
        yield 'missing service' => ['none:first', OutOfBoundsException::class, 'No service none.'];
    }

    public function testStaticAndMagicMethodsRun()
    {
        $dispatcher = $this->dispatcher(['one:fixed', 'magic:anything', 'two:second']);
        CompiledFirstListener::$shared = $this;
        try {
            $dispatcher->dispatch(new Event(), 'item');
            $dispatcher->dispatch(new Event(), 'item');
        } finally {
            CompiledFirstListener::$shared = null;
        }
        self::assertSame(['get one', 'fixed', 'get magic', 'magic anything 3', 'get two', 'two second', 'fixed', 'magic anything 3', 'two second'], $this->log);
    }

    public function testReferencesOnlyChangeTheFirstArgumentsOfTheirListener()
    {
        set_error_handler(static fn (int $code, string $message) => throw new ErrorException($message));
        try {
            $dispatcher = $this->dispatcher(['one:replace', 'two:name']);
            $event = new Event();
            self::assertSame($event, $dispatcher->dispatch($event, 'item'));
            self::assertNotSame($event, $dispatcher->dispatch($event, 'item'));
        } finally {
            restore_error_handler();
        }
        self::assertSame(['get one', 'one replace', 'get two', 'two item', 'one replace', 'two changed'], $this->log);
    }

    public function testNestedDispatchAndShutdownShareTheServices()
    {
        $dispatcher = $this->dispatcher(['one:nested', 'two:second']);
        $dispatcher->dispatch(new Event(), 'item');
        self::assertSame(['get one', 'one nested', 'one nested', 'get two', 'two second', 'two second'], $this->log);
        $this->log = [];
        $dispatcher->shutdown();
        $dispatcher->dispatch(new Event(), 'item');
        self::assertSame(['get one', 'one nested', 'one nested', 'get two', 'two second', 'two second'], $this->log);
    }

    /** @param list<string> $listeners */
    private function dispatcher(array $listeners): CompiledEventDispatcher
    {
        $locator = new class($this) implements ContainerInterface {
            public function __construct(private CompiledFirstDispatchTest $test)
            {
            }

            public function has(string $id): bool
            {
                return true;
            }

            public function get(string $id): mixed
            {
                $this->test->log[] = 'get '.$id;

                return match ($id) {
                    'none' => throw new OutOfBoundsException('No service none.'),
                    'null' => null,
                    'magic' => new CompiledFirstMagicListener($this->test, $id),
                    default => new CompiledFirstListener($this->test, $id),
                };
            }
        };

        return new CompiledEventDispatcher(['item' => [10 => array_map(static fn ($listener) => explode(':', $listener), $listeners)]], $locator);
    }
}

class CompiledFirstListener
{
    public static ?CompiledFirstDispatchTest $shared = null;

    public function __construct(protected CompiledFirstDispatchTest $test, protected string $id)
    {
    }

    public function first(): void
    {
        $this->test->log[] = $this->id.' first';
    }

    public function second(): void
    {
        $this->test->log[] = $this->id.' second';
    }

    public function stop(object $event): void
    {
        $this->test->log[] = $this->id.' stop';
        if ($event instanceof Event) {
            $event->stopPropagation();
        }
    }

    public function fail(): void
    {
        $this->test->log[] = $this->id.' fail';

        throw new LogicException($this->id.' failed');
    }

    public function replace(object &$event, string &$name, CompiledEventDispatcher &$dispatcher): void
    {
        $this->test->log[] = $this->id.' replace';
        $event = new Event();
        $name = 'changed';
    }

    public function name(object $event, string $name): void
    {
        $this->test->log[] = $this->id.' '.$name;
    }

    public function nested(object $event, string $name, CompiledEventDispatcher $dispatcher): void
    {
        $this->test->log[] = $this->id.' nested';
        if (!$event instanceof CompiledFirstInnerEvent) {
            $dispatcher->dispatch(new CompiledFirstInnerEvent(), $name);
        }
    }

    public static function fixed(): void
    {
        self::$shared->log[] = 'fixed';
    }

    public function four(object $event, string $name, CompiledEventDispatcher $dispatcher, int $extra): void
    {
    }

    private function hidden(): void
    {
    }
}

class CompiledFirstInnerEvent extends Event
{
}

class CompiledFirstMagicListener extends CompiledFirstListener
{
    public function __call(string $method, array $arguments): void
    {
        $this->test->log[] = $this->id.' '.$method.' '.count($arguments);
    }
}
