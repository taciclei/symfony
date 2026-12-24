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
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\Event;

final class SubscriberDirectRegistrationTest extends TestCase
{
    #[DataProvider('declarations')]
    public function testDeclarationsKeepTheirOrderAndPriority(array $events, array $expected)
    {
        DirectlyDeclaredSubscriber::$events = $events;
        $subscriber = new DirectlyDeclaredSubscriber();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $actual = [];
        foreach ($dispatcher->getListeners() as $name => $listeners) {
            foreach ($listeners as $listener) {
                self::assertSame($subscriber, $listener[0]);
                $actual[] = [$name, $listener[1], $dispatcher->getListenerPriority($name, $listener)];
            }
        }
        self::assertSame($expected, $actual);
        $dispatcher->removeSubscriber($subscriber);
        self::assertSame([], $dispatcher->getListeners());
    }

    public static function declarations(): iterable
    {
        yield 'method' => [['a' => 'first'], [['a', 'first', 0]]];
        yield 'priority' => [['a' => ['first', 5]], [['a', 'first', 5]]];
        yield 'named' => [['a' => ['method' => 'first', 'priority' => -2]], [['a', 'first', -2]]];
        yield 'ignored name' => [['a' => ['first', 'priority' => 5]], [['a', 'first', 0]]];
        yield 'list' => [['a' => [['first', 1], ['second'], ['method' => 'third', 1 => 7]]], [['a', 'third', 7], ['a', 'first', 1], ['a', 'second', 0]]];
        yield 'numeric name' => [['42' => 'first', 'b' => ['second', null]], [[42, 'first', 0], ['b', 'second', 0]]];
        yield 'empty constraint' => [['a' => ['method' => 'first', 'before' => []]], [['a', 'first', 0]]];
    }

    public function testAnInvalidPriorityStopsTheRegistration()
    {
        DirectlyDeclaredSubscriber::$events = ['a' => 'first', 'b' => ['second', 'high'], 'c' => 'third'];
        $dispatcher = new EventDispatcher();
        try {
            $dispatcher->addSubscriber(new DirectlyDeclaredSubscriber());
            self::fail('The priority must be rejected.');
        } catch (TypeError $e) {
            self::assertStringContainsString('Argument #3 ($priority) must be of type int, string given', $e->getMessage());
        }
        self::assertSame(['a'], array_keys($dispatcher->getListeners()));
    }

    public function testOverriddenMethodsReceiveEachListener()
    {
        DirectlyDeclaredSubscriber::$events = ['a' => 'first', 'b' => [['second', 3]]];
        $dispatcher = new class extends EventDispatcher {
            public array $calls = [];

            public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
            {
                $this->calls[] = ['add', $eventName, $priority];
                parent::addListener($eventName, $listener, $priority);
            }

            public function removeListener(string $eventName, callable|array $listener): void
            {
                $this->calls[] = ['remove', $eventName];
                parent::removeListener($eventName, $listener);
            }
        };
        $dispatcher->addSubscriber($subscriber = new DirectlyDeclaredSubscriber());
        $dispatcher->removeSubscriber($subscriber);
        self::assertSame([['add', 'a', 0], ['add', 'b', 3], ['remove', 'a'], ['remove', 'b']], $dispatcher->calls);
    }

    public function testASubscriberAddedAfterADispatchRuns()
    {
        DirectlyDeclaredSubscriber::$events = ['a' => 'first'];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($first = new DirectlyDeclaredSubscriber());
        $dispatcher->dispatch(new Event(), 'a');
        $dispatcher->addSubscriber($second = new DirectlyDeclaredSubscriber());
        $dispatcher->dispatch(new Event(), 'a');
        $dispatcher->removeSubscriber($first);
        $dispatcher->dispatch(new Event(), 'a');
        self::assertSame([2, 2], [$first->calls, $second->calls]);
    }

    public function testAReplacedEventWithoutPropagationFails()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('a', static function (object &$event) { $event = new stdClass(); });
        $dispatcher->addListener('a', static function () {});
        $dispatcher->dispatch(new stdClass(), 'a');
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Call to undefined method stdClass::isPropagationStopped()');
        $dispatcher->dispatch(new Event(), 'a');
    }
}

final class DirectlyDeclaredSubscriber implements EventSubscriberInterface
{
    public static array $events = [];
    public int $calls = 0;

    public static function getSubscribedEvents(): array
    {
        return self::$events;
    }

    public function first(): void
    {
        ++$this->calls;
    }

    public function second(): void
    {
    }

    public function third(): void
    {
    }
}
