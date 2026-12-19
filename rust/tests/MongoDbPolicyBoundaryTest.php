<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use MongoDB\Client;
use MongoDB\Driver\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MongoDbSessionHandler;

require_once __DIR__.'/Fixtures/MemcachedPolicyFunctions.php';
require_once __DIR__.'/Fixtures/MongoDbPolicyFunctions.php';

final class MongoDbPolicyBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['mongo_policy_merge'], $GLOBALS['memcached_policy']);
    }

    public static function provideMissingOptions(): array
    {
        return [[[]], [['database' => 'db']], [['collection' => 'sessions']], [['database' => null, 'collection' => 'sessions']], [['database' => 'db', 'collection' => null]]];
    }

    #[DataProvider('provideMissingOptions')]
    public function testMissingOptionsFailBeforePublishingTheManager(array $options)
    {
        $handler = (new ReflectionClass(MongoDbSessionHandler::class))->newInstanceWithoutConstructor();
        try {
            $handler->__construct(new Manager('mongodb://127.0.0.1:1'), $options);
            self::fail('Expected missing options.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('You must provide the "database" and "collection" option for MongoDBSessionHandler.', $error->getMessage());
        }
        self::assertFalse((new ReflectionProperty(MongoDbSessionHandler::class, 'manager'))->isInitialized($handler));
    }

    public function testClientResolutionAndMergeKeepPublicationOrder()
    {
        $manager = new Manager('mongodb://127.0.0.1:1');
        $client = new class($manager) extends Client {
            public bool $observed = false;

            public function __construct(private Manager $manager)
            {
            }

            public function getManager(): Manager
            {
                foreach (debug_backtrace() as $frame) {
                    if ('symfony_rust_mongodb_construct' === $frame['function']) {
                        $this->observed = true;
                    }
                }

                return $this->manager;
            }
        };
        $handler = (new ReflectionClass(MongoDbSessionHandler::class))->newInstanceWithoutConstructor();
        $GLOBALS['mongo_policy_merge'] = function (array $defaults, array $options) use ($handler, $manager): array {
            self::assertSame($manager, $this->property($handler, 'manager'));
            self::assertSame('db.sessions', $this->property($handler, 'namespace'));
            self::assertFalse((new ReflectionProperty(MongoDbSessionHandler::class, 'options'))->isInitialized($handler));
            self::assertSame(['id_field' => '_id', 'data_field' => 'data', 'time_field' => 'time', 'expiry_field' => 'expires_at'], $defaults);

            return array_merge($defaults, $options);
        };
        $handler->__construct($client, ['database' => 'db', 'collection' => 'sessions', 'ttl' => '19']);
        self::assertSame(19, $this->property($handler, 'ttl'));
        self::assertSame(extension_loaded('symfony_rust'), $client->observed);
    }

    public function testNumericOptionsAndEscapedReferencesSurviveMerging()
    {
        $value = 'before';
        $options = ['database' => 'db', 'collection' => 'sessions', 8 => 'first', -3 => 'second', 'data_field' => &$value];
        $handler = new MongoDbSessionHandler(new Manager('mongodb://127.0.0.1:1'), $options);
        $value = 'after';
        self::assertSame(['id_field' => '_id', 'data_field' => 'after', 'time_field' => 'time', 'expiry_field' => 'expires_at', 'database' => 'db', 'collection' => 'sessions', 'first', 'second'], $this->property($handler, 'options'));
        self::assertNull($this->property($handler, 'ttl'));
    }

    public function testInvalidTtlRetainsTheMergedOptions()
    {
        $handler = (new ReflectionClass(MongoDbSessionHandler::class))->newInstanceWithoutConstructor();
        try {
            $handler->__construct(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions', 'ttl' => []]);
            self::fail('Expected invalid TTL.');
        } catch (TypeError) {
        }
        self::assertSame([], $this->property($handler, 'options')['ttl']);
        self::assertFalse((new ReflectionProperty(MongoDbSessionHandler::class, 'ttl'))->isInitialized($handler));
    }

    public function testNamespaceConversionFailureRetainsTheManagerOnly()
    {
        $manager = new Manager('mongodb://127.0.0.1:1');
        $handler = (new ReflectionClass(MongoDbSessionHandler::class))->newInstanceWithoutConstructor();
        try {
            $handler->__construct($manager, ['database' => new stdClass(), 'collection' => 'sessions']);
            self::fail('Expected invalid database.');
        } catch (Error) {
        }
        self::assertSame($manager, $this->property($handler, 'manager'));
        self::assertFalse((new ReflectionProperty(MongoDbSessionHandler::class, 'namespace'))->isInitialized($handler));
        self::assertFalse((new ReflectionProperty(MongoDbSessionHandler::class, 'options'))->isInitialized($handler));
    }

    public static function provideClocks(): array
    {
        return [[100, 0, '100000'], [100, 7, '107000'], [100, -102, '-2000'], ['100', 3, '103000'], [false, 0, '0']];
    }

    #[DataProvider('provideClocks')]
    public function testMillisecondsKeepCustomClockArithmetic(mixed $clock, int $seconds, string $expected)
    {
        $GLOBALS['memcached_policy'] = ['events' => [], 'time' => $clock, 'target' => 'symfony_rust_mongodb_clock', 'observed' => false];
        $handler = new MongoDbSessionHandler(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions']);
        self::assertSame($expected, (string) (new ReflectionMethod(MongoDbSessionHandler::class, 'getUTCDateTime'))->invoke($handler, $seconds));
        self::assertSame([['clock', []]], $GLOBALS['memcached_policy']['events']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['memcached_policy']['observed']);
    }

    public function testFloatingClockIsRejectedByTheBsonConstructor()
    {
        $GLOBALS['memcached_policy'] = ['events' => [], 'time' => 100.0, 'target' => '', 'observed' => false];
        $handler = new MongoDbSessionHandler(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions']);
        $this->expectException(MongoDB\Driver\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected integer or object, float given');
        (new ReflectionMethod(MongoDbSessionHandler::class, 'getUTCDateTime'))->invoke($handler, 3);
    }

    public function testClockFailureKeepsTheOriginalException()
    {
        $error = new LogicException('clock failed');
        $GLOBALS['memcached_policy'] = ['events' => [], 'time' => static fn () => throw $error, 'target' => '', 'observed' => false];
        $handler = new MongoDbSessionHandler(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions']);
        try {
            (new ReflectionMethod(MongoDbSessionHandler::class, 'getUTCDateTime'))->invoke($handler);
            self::fail('Expected clock failure.');
        } catch (LogicException $actual) {
            self::assertSame($error, $actual);
        }
    }

    public function testEmptyTimestampDelegatesToVirtualDestroyWithoutReadingTtl()
    {
        $handler = new class(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions', 'ttl' => static fn () => throw new LogicException('unexpected ttl')]) extends MongoDbSessionHandler {
            public array $calls = [];
            public bool $observed = false;

            public function destroy(#[SensitiveParameter] string $sessionId): bool
            {
                $this->calls[] = $sessionId;
                foreach (debug_backtrace() as $frame) {
                    if ('symfony_rust_mongodb_timestamp' === $frame['function']) {
                        $this->observed = true;
                    }
                }

                return false;
            }
        };
        self::assertFalse($handler->updateTimestamp("id\0\xff", ''));
        self::assertSame(["id\0\xff"], $handler->calls);
        self::assertSame(extension_loaded('symfony_rust'), $handler->observed);
    }

    public static function provideTtlValues(): array
    {
        return [[0], [-4], [9], ['12'], [12.0], [false], [null]];
    }

    #[DataProvider('provideTtlValues')]
    public function testWriteAndTimestampEvaluateTtlBeforeTheClock(mixed $value)
    {
        foreach (['write', 'updateTimestamp'] as $method) {
            $events = [];
            $native = false;
            $error = new LogicException('stop at clock');
            $GLOBALS['memcached_policy'] = ['events' => [], 'time' => static function () use (&$events, $error) {
                $events[] = 'clock';
                throw $error;
            }, 'target' => '', 'observed' => false];
            $handler = new MongoDbSessionHandler(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions', 'ttl' => static function () use (&$events, &$native, $value) {
                $events[] = 'ttl';
                foreach (debug_backtrace() as $frame) {
                    if ('symfony_rust_mongodb_ttl' === $frame['function']) {
                        $native = true;
                    }
                }

                return $value;
            }]);
            try {
                $handler->$method('id', '0');
                self::fail('Expected clock failure.');
            } catch (LogicException $actual) {
                self::assertSame($error, $actual);
            }
            self::assertSame(['ttl', 'clock'], $events);
            self::assertSame(extension_loaded('symfony_rust'), $native);
        }
    }

    public function testInvalidTtlCallbackResultFailsBeforeTheClock()
    {
        $GLOBALS['memcached_policy'] = ['events' => [], 'time' => 100, 'target' => '', 'observed' => false];
        $handler = new MongoDbSessionHandler(new Manager('mongodb://127.0.0.1:1'), ['database' => 'db', 'collection' => 'sessions', 'ttl' => static fn () => []]);
        try {
            $handler->updateTimestamp('id', 'data');
            self::fail('Expected invalid TTL.');
        } catch (TypeError $error) {
            self::assertStringContainsString('getUTCDateTime(): Argument #1 ($additionalSeconds) must be of type int, array given', $error->getMessage());
        }
        self::assertSame([], $GLOBALS['memcached_policy']['events']);
    }

    private function property(object $handler, string $name): mixed
    {
        return (new ReflectionProperty(MongoDbSessionHandler::class, $name))->getValue($handler);
    }
}
