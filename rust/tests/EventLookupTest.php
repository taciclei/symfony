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
use Symfony\Component\EventDispatcher\GenericEvent;

final class EventLookupTest extends TestCase
{
    public function testArgumentSignaturesAndCallingConventions()
    {
        $event = new GenericEvent(null, [42 => 'answer']);
        foreach (['getArgument' => 'mixed', 'hasArgument' => 'bool'] as $name => $return) {
            $method = new ReflectionMethod($event, $name);
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame(GenericEvent::class, $method->getDeclaringClass()->name);
            self::assertSame($return, (string) $method->getReturnType());
            self::assertSame(1, $method->getNumberOfRequiredParameters());
            self::assertCount(1, $method->getParameters());
            $key = $method->getParameters()[0];
            self::assertSame('key', $key->name);
            self::assertSame('string', (string) $key->getType());
            self::assertFalse($key->isPassedByReference());
            self::assertSame($event->$name(key: '42'), $event->$name(42, true));
            try {
                eval('declare(strict_types=1); $event->$name(42);');
                self::fail('A strict call should reject an integer key.');
            } catch (TypeError $error) {
                self::assertStringContainsString(GenericEvent::class."::$name(): Argument #1 (\$key) must be of type string, int given, called in ".__FILE__, $error->getMessage());
            }
        }
    }

    public function testStoredNullAndReferencedValuesStayLive()
    {
        $key = "0\0\xff";
        $value = null;
        $event = new GenericEvent(null, [$key => &$value, 42 => 0, '042' => 1]);
        self::assertTrue($event->hasArgument($key));
        self::assertNull($event->getArgument($key));
        $value = ['data'];
        $snapshot = $event->getArgument($key);
        $snapshot[] = 'copy';
        self::assertSame(['data'], $value);
        self::assertSame(0, $event->getArgument('42'));
        self::assertSame(1, $event->getArgument('042'));
        $event->setArguments();
        self::assertFalse($event->hasArgument($key));
        try {
            $event->getArgument($key);
            self::fail('A removed argument should throw.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Argument "'.$key.'" not found.', $error->getMessage());
        }
    }

    public function testStringConversionCanReplaceTheTableBeforeARead()
    {
        $event = new GenericEvent(null, ['key' => 'stale']);
        $key = new class($event) implements Stringable {
            public function __construct(private GenericEvent $event)
            {
            }

            public function __toString(): string
            {
                $this->event->setArguments(['key' => 'updated']);

                return 'key';
            }
        };
        self::assertSame('updated', $event->getArgument($key));
    }

    public function testOverridesCanChangeTheValueDuringLookup()
    {
        $event = new class extends GenericEvent {
            public int $calls = 0;

            public function hasArgument(string $key): bool
            {
                $this->setArgument($key, ++$this->calls);

                return parent::hasArgument($key);
            }

            private function getArgumentScoped(): never
            {
                throw new LogicException('A private method was intercepted.');
            }
        };
        self::assertSame(1, $event->getArgument('key'));
        self::assertSame(2, $event['key']);
        self::assertSame(2, $event->calls);
    }

    public function testNumericAndBinaryEventNamesKeepTheFirstPriorityInCurrentOrder()
    {
        $dispatcher = new EventDispatcher();
        $target = static fn () => null;
        $other = static fn () => null;
        foreach (['42', '042', '', "event\0\xff"] as $name) {
            $dispatcher->addListener($name, $other, -3);
            $dispatcher->addListener($name, $target, -3);
            $dispatcher->addListener($name, $target, \PHP_INT_MAX);
            $dispatcher->removeListener($name, $other);
            self::assertNull($dispatcher->getListenerPriority($name, $other));
            self::assertSame(-3, $dispatcher->getListenerPriority(listener: $target, eventName: $name));
            self::assertSame([$target, $target], $dispatcher->getListeners($name));
            self::assertSame(\PHP_INT_MAX, $dispatcher->getListenerPriority($name, $target));
            $dispatcher->removeListener($name, $target);
            self::assertNull($dispatcher->getListenerPriority($name, $target));
        }
    }

    public function testMethodClosuresMatchTheSameReceiverAndLazyRemovalRunsOnce()
    {
        $dispatcher = new EventDispatcher();
        $service = new class {
            public function handle(): void
            {
            }
        };
        $calls = 0;
        $dispatcher->addListener('foo', [static function () use ($service, &$calls) {
            ++$calls;

            return $service;
        }, 'handle'], 8);
        $dispatcher->addListener('foo', $service->handle(...), -5);
        self::assertSame(-5, $dispatcher->getListenerPriority('foo', $service->handle(...)));
        self::assertNull($dispatcher->getListenerPriority('foo', (clone $service)->handle(...)));
        self::assertSame(0, $calls);
        $dispatcher->removeListener('foo', [$service, 'handle']);
        self::assertSame(0, $calls);
        self::assertSame(-5, $dispatcher->getListenerPriority('foo', $service->handle(...)));
        self::assertSame(1, $calls);
        self::assertNull($dispatcher->getListenerPriority('foo', [$service, 'handle']));
        self::assertSame(1, $calls);
    }

    public function testRepeatedRegistrationsReleaseEachResultBeforeAdvancing()
    {
        $dispatcher = new EventDispatcher();
        $count = 0;
        $listener = static function () use (&$count) {
            return new class(++$count) {
                public function __construct(private int $iteration)
                {
                }

                public function __destruct()
                {
                    if (5 === $this->iteration) {
                        throw new LogicException('Result released.');
                    }
                }
            };
        };
        for ($i = 0; $i < 3; ++$i) {
            $dispatcher->addListener('foo', $listener);
        }
        $dispatcher->dispatch(new stdClass(), 'foo');
        try {
            $dispatcher->dispatch(new stdClass(), 'foo');
            self::fail('A result destructor must interrupt the dispatch.');
        } catch (LogicException $error) {
            self::assertSame('Result released.', $error->getMessage());
        }
        self::assertSame(5, $count);
        $dispatcher->dispatch(new stdClass(), 'foo');
        self::assertSame(8, $count);
    }
}
