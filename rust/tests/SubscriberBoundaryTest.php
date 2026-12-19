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

final class SubscriberBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        BoundarySubscriber::$events = [];
        BoundarySubscriber::$frames = [];
    }

    #[DataProvider('definitions')]
    public function testFormatsPreserveVirtualCallsAndArgumentCounts(array $events, array $expected)
    {
        BoundarySubscriber::$events = $events;
        $subscriber = new BoundarySubscriber();
        $dispatcher = new RecordingSubscriberDispatcher();
        $dispatcher->addSubscriber($subscriber);

        self::assertSame($expected, $dispatcher->added);
        $dispatcher->removeSubscriber($subscriber);
        self::assertSame(array_map(static fn ($call) => [$call[0], $call[1]], $expected), $dispatcher->removed);
        self::assertFalse($dispatcher->hasListeners());
    }

    public static function definitions(): iterable
    {
        yield [[], []];
        yield [['event' => 'onEvent'], [['event', 'onEvent', 0, 2]]];
        yield [['event' => ['onEvent']], [['event', 'onEvent', 0, 3]]];
        yield [['event' => ['onEvent', '9']], [['event', 'onEvent', 9, 3]]];
        yield [['event' => ['method' => 'onEvent', 'priority' => true]], [['event', 'onEvent', 1, 3]]];
        yield [['event' => ['method' => 'onEvent', 'priority' => null]], [['event', 'onEvent', 0, 3]]];
        yield [['event' => [['method' => 'onEvent', 'priority' => -2], ['other', 3], ['method' => 'other', 1 => 4]]], [['event', 'onEvent', -2, 3], ['event', 'other', 3, 3], ['event', 'other', 4, 3]]];
        yield [['event' => ['onEvent', 'before' => 'ignored']], [['event', 'onEvent', 0, 3]]];
        yield [['event' => ['method' => 'other', 0 => 'onEvent', 'priority' => 0, 'after' => 'ignored']], [['event', 'other', 0, 3]]];
        yield [['event' => [['method' => null, 0 => 'onEvent']]], [['event', 'onEvent', 0, 3]]];
        yield [[0 => 'onEvent', -1 => 'other', "binary\xff\0event" => ['onEvent']], [['0', 'onEvent', 0, 2], ['-1', 'other', 0, 2], ["binary\xff\0event", 'onEvent', 0, 3]]];
    }

    public function testBothOperationsReadSubscriptionsThroughTheSelectedBackend()
    {
        BoundarySubscriber::$events = ['event' => 'onEvent'];
        $subscriber = new BoundarySubscriber();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $dispatcher->removeSubscriber($subscriber);

        self::assertCount(2, BoundarySubscriber::$frames);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_add_subscriber', BoundarySubscriber::$frames[0], true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_remove_subscriber', BoundarySubscriber::$frames[1], true));
    }

    #[DataProvider('constraints')]
    public function testDefaultPriorityUsesPhpArrayCastSemantics(mixed $constraint, bool $rejected)
    {
        BoundarySubscriber::$events = ['event' => ['method' => 'onEvent', 'before' => $constraint]];
        $dispatcher = new EventDispatcher();
        $subscriber = new BoundarySubscriber();
        if ($rejected) {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('The "before"/"after" keys of "BoundarySubscriber::getSubscribedEvents()" for event "event" need a "priority" when the subscriber is added with "addSubscriber()": they only apply to subscribers registered as services.');
        }
        $dispatcher->addSubscriber($subscriber);
        self::assertSame(0, $dispatcher->getListenerPriority('event', [$subscriber, 'onEvent']));
    }

    public static function constraints(): iterable
    {
        yield [null, false];
        yield [[], false];
        yield [new stdClass(), false];
        yield ['', true];
        yield [false, true];
        yield [0, true];
        yield ['0', true];
        yield [['other'], true];
        yield [(object) ['private' => false], true];
    }

    public function testConstraintFailureKeepsPreviouslyRegisteredListeners()
    {
        BoundarySubscriber::$events = ['event' => [['onEvent', 8], ['other', 'after' => 'missing']]];
        $dispatcher = new EventDispatcher();
        $subscriber = new BoundarySubscriber();
        try {
            $dispatcher->addSubscriber($subscriber);
            self::fail('The ordering constraint must be rejected.');
        } catch (LogicException) {
            self::assertSame([[$subscriber, 'onEvent']], $dispatcher->getListeners('event'));
            self::assertSame(8, $dispatcher->getListenerPriority('event', [$subscriber, 'onEvent']));
        }
    }

    public function testRemovalReadsTheCurrentDeclaration()
    {
        BoundarySubscriber::$events = ['event' => 'onEvent'];
        $dispatcher = new EventDispatcher();
        $subscriber = new BoundarySubscriber();
        $dispatcher->addSubscriber($subscriber);
        BoundarySubscriber::$events = ['event' => 'other'];
        $dispatcher->addListener('event', [$subscriber, 'other']);
        $dispatcher->removeSubscriber($subscriber);

        self::assertSame([[$subscriber, 'onEvent']], $dispatcher->getListeners('event'));
        self::assertCount(2, BoundarySubscriber::$frames);
    }

    public function testReferencedDeclarationsCanChangeBetweenVirtualCalls()
    {
        $row = ['method' => 'onEvent'];
        BoundarySubscriber::$events = ['first' => 'onEvent', 'second' => &$row];
        $dispatcher = new class($row) extends EventDispatcher {
            public function __construct(private array &$row)
            {
                parent::__construct();
            }

            public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
            {
                parent::addListener($eventName, $listener, $priority);
                $this->row['method'] = 'other';
            }
        };
        $subscriber = new BoundarySubscriber();
        $dispatcher->addSubscriber($subscriber);

        self::assertSame([[$subscriber, 'onEvent']], $dispatcher->getListeners('first'));
        self::assertSame([[$subscriber, 'other']], $dispatcher->getListeners('second'));
    }

    public function testVirtualCallbackExceptionsKeepTheirIdentity()
    {
        $exception = new RuntimeException('registration');
        $dispatcher = new class($exception) extends EventDispatcher {
            public function __construct(private RuntimeException $exception)
            {
                parent::__construct();
            }

            public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
            {
                throw $this->exception;
            }
        };
        BoundarySubscriber::$events = ['event' => 'onEvent'];
        try {
            $dispatcher->addSubscriber(new BoundarySubscriber());
            self::fail('The overridden method must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testInvalidDeclarationsKeepPhpWarnings()
    {
        BoundarySubscriber::$events = ['event' => []];
        set_error_handler(static function ($severity, $message) { throw new ErrorException($message, 0, $severity); });
        try {
            $this->expectException(ErrorException::class);
            $this->expectExceptionMessage('Undefined array key 0');
            (new EventDispatcher())->addSubscriber(new BoundarySubscriber());
        } finally {
            restore_error_handler();
        }
    }

    public function testArrayAccessDeclarationsKeepOffsetAccessOrder()
    {
        $params = new class implements ArrayAccess {
            public array $calls = [];

            public function offsetExists(mixed $offset): bool
            {
                $this->calls[] = 'isset:'.$offset;

                return 'method' === $offset;
            }

            public function offsetGet(mixed $offset): mixed
            {
                $this->calls[] = 'get:'.$offset;

                return 'method' === $offset ? 'onEvent' : null;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
        BoundarySubscriber::$events = ['event' => $params];
        $dispatcher = new EventDispatcher();
        $this->expectException(TypeError::class);
        try {
            $dispatcher->addSubscriber(new BoundarySubscriber());
        } finally {
            self::assertSame(['isset:method', 'get:method', 'isset:priority'], $params->calls);
        }
    }

    public function testTraversableGroupsKeepPhpIteration()
    {
        BoundarySubscriber::$events = ['event' => new ArrayObject([['onEvent', 3], ['other']])];
        $dispatcher = new EventDispatcher();
        $subscriber = new BoundarySubscriber();
        $dispatcher->addSubscriber($subscriber);

        self::assertSame([[$subscriber, 'onEvent'], [$subscriber, 'other']], $dispatcher->getListeners('event'));
        self::assertSame(3, $dispatcher->getListenerPriority('event', [$subscriber, 'onEvent']));
    }

    public function testInvalidScalarGroupsKeepWarningsWithoutThrowingAnExtraException()
    {
        BoundarySubscriber::$events = ['event' => 0];
        $warnings = [];
        set_error_handler(static function ($severity, $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        });
        $dispatcher = new EventDispatcher();
        try {
            $dispatcher->addSubscriber(new BoundarySubscriber());
        } finally {
            restore_error_handler();
        }

        self::assertSame(['Trying to access array offset on int', 'foreach() argument must be of type array|object, int given'], $warnings);
        self::assertFalse($dispatcher->hasListeners());
    }

    public function testInheritedDeclarationsUseLateStaticBinding()
    {
        $subscriber = new class extends LateBoundSubscriber {
            public const string METHOD = 'other';
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);

        self::assertSame([[$subscriber, 'other']], $dispatcher->getListeners('event'));
        $dispatcher->removeSubscriber($subscriber);
        self::assertFalse($dispatcher->hasListeners());
    }

    public function testConstraintErrorsKeepBinaryEventNames()
    {
        $name = "binary\xff\0event";
        BoundarySubscriber::$events = [$name => ['method' => 'onEvent', 'after' => 'other']];
        try {
            (new EventDispatcher())->addSubscriber(new BoundarySubscriber());
            self::fail('The constraint must be rejected.');
        } catch (LogicException $exception) {
            self::assertSame('The "before"/"after" keys of "BoundarySubscriber::getSubscribedEvents()" for event "'.$name.'" need a "priority" when the subscriber is added with "addSubscriber()": they only apply to subscribers registered as services.', $exception->getMessage());
        }
    }
}

class BoundarySubscriber implements EventSubscriberInterface
{
    public static array $events = [];
    public static array $frames = [];

    public static function getSubscribedEvents(): array
    {
        self::$frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

        return self::$events;
    }

    public function onEvent(): void
    {
    }

    public function other(): void
    {
    }
}

class RecordingSubscriberDispatcher extends EventDispatcher
{
    public array $added = [];
    public array $removed = [];

    public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
    {
        $this->added[] = [$eventName, $listener[1], $priority, func_num_args()];
        parent::addListener($eventName, $listener, $priority);
    }

    public function removeListener(string $eventName, callable|array $listener): void
    {
        $this->removed[] = [$eventName, $listener[1]];
        parent::removeListener($eventName, $listener);
    }
}

class LateBoundSubscriber extends BoundarySubscriber
{
    public const string METHOD = 'onEvent';

    public static function getSubscribedEvents(): array
    {
        return ['event' => static::METHOD];
    }
}
