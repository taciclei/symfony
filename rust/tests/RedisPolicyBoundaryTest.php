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
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;

require_once __DIR__.'/Fixtures/RedisPolicyFunctions.php';

final class RedisPolicyBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['redis_policy'] = ['events' => [], 'target' => '', 'observed' => false];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['redis_policy']);
    }

    public static function provideOptions(): array
    {
        return [[[], 'sf_s', null], [['prefix' => null, 'ttl' => null], 'sf_s', null], [['prefix' => 17, 'ttl' => '29'], '17', 29], [['prefix' => "raw\xff", 'ttl' => 0], "raw\xff", 0]];
    }

    #[DataProvider('provideOptions')]
    public function testOptionsKeepNullDefaultsAndTypedConversions(array $options, string $prefix, ?int $ttl)
    {
        $this->target('construct');
        $handler = new RedisPolicyHandler(new RedisPolicyClient(), $options);
        self::assertSame($prefix, (new ReflectionProperty(RedisSessionHandler::class, 'prefix'))->getValue($handler));
        self::assertSame($ttl, (new ReflectionProperty(RedisSessionHandler::class, 'ttl'))->getValue($handler));
        $this->native();
    }

    public function testUnsupportedOptionsKeepOriginalOrderAndNumericKeys()
    {
        $this->target('construct');
        try {
            new RedisPolicyHandler(new RedisPolicyClient(), ['prefix' => [], 'z' => 1, 4 => 2, 'ttl' => 9, 'a' => 3]);
            self::fail('Expected invalid options.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The following options are not supported "z, 4, a".', $error->getMessage());
        }
        $this->native();
    }

    public function testConstructorFailureKeepsThePromotedClientAndFirstProperty()
    {
        $handler = (new ReflectionClass(RedisPolicyHandler::class))->newInstanceWithoutConstructor();
        $client = new RedisPolicyClient();
        try {
            $handler->__construct($client, ['prefix' => 'published', 'ttl' => []]);
            self::fail('Expected invalid TTL.');
        } catch (TypeError) {
        }
        self::assertSame($client, (new ReflectionProperty(RedisSessionHandler::class, 'redis'))->getValue($handler));
        self::assertSame('published', (new ReflectionProperty(RedisSessionHandler::class, 'prefix'))->getValue($handler));
        self::assertFalse((new ReflectionProperty(RedisSessionHandler::class, 'ttl'))->isInitialized($handler));
    }

    public static function provideReads(): array
    {
        return [[null, ''], [false, ''], [0, ''], ['0', ''], ['', ''], ['body', 'body'], [21, '21'], [true, '1']];
    }

    #[DataProvider('provideReads')]
    public function testReadDistinguishesFalseyValuesFromCoercedData(mixed $value, string $expected)
    {
        $client = new RedisPolicyClient();
        $client->responses['get'] = $value;
        $handler = new RedisPolicyHandler($client, ['prefix' => "p\0"]);
        $this->target('read');
        self::assertSame($expected, $handler->readRaw("id\xff"));
        self::assertSame([['get', ["p\0id\xff"]]], $this->events());
        $this->native();
    }

    public function testReadErrorReplyIsFalseWithoutStringConversion()
    {
        $client = new RedisPolicyClient();
        $client->responses['get'] = new RedisPolicyError();
        $handler = new RedisPolicyHandler($client);
        $this->target('read');
        self::assertFalse($handler->readRaw('id'));
        $this->native();
    }

    public static function provideWrites(): array
    {
        return [[null, false], [false, false], [0, false], ['0', false], [1, true], ['OK', true], [[], false], [['x'], true]];
    }

    #[DataProvider('provideWrites')]
    public function testWritesSelectBooleanSuccess(mixed $value, bool $expected)
    {
        $client = new RedisPolicyClient();
        $client->responses['setEx'] = $value;
        $handler = new RedisPolicyHandler($client, ['ttl' => 19]);
        $this->target('write');
        self::assertSame($expected, $handler->writeRaw('id', 'body'));
        self::assertSame([['setEx', ['sf_sid', 19, 'body']]], $this->events());
        $this->native();
    }

    public function testWriteErrorReplyIsNotSuccess()
    {
        $client = new RedisPolicyClient();
        $client->responses['setEx'] = new RedisPolicyError();
        $handler = new RedisPolicyHandler($client);
        self::assertFalse($handler->writeRaw('id', 'body'));
    }

    public function testTtlClosureIsEvaluatedForEveryWriteAndNullUsesIni()
    {
        $client = new RedisPolicyClient();
        $client->responses['setEx'] = true;
        $values = [null, 0, '12.8'];
        $handler = new RedisPolicyHandler($client, ['ttl' => static function () use (&$values) { return array_shift($values); }]);
        $this->target('write');
        foreach ([(int) ini_get('session.gc_maxlifetime'), 0, 12] as $expected) {
            self::assertTrue($handler->writeRaw('id', 'body'));
            self::assertSame($expected, $this->events()[count($this->events()) - 1][1][1]);
        }
        $this->native();
    }

    public function testTtlFailureStopsBeforeTheClientCall()
    {
        $client = new RedisPolicyClient();
        $handler = new RedisPolicyHandler($client, ['ttl' => static fn () => throw new LogicException('ttl failed')]);
        $GLOBALS['redis_policy']['events'] = [];
        try {
            $handler->writeRaw('id', 'body');
            self::fail('Expected failure.');
        } catch (LogicException $error) {
            self::assertSame('ttl failed', $error->getMessage());
        }
        self::assertSame([], $this->events());
    }

    public function testEmptyTimestampUsesTheVirtualDestroyBeforeTtl()
    {
        $handler = new RedisPolicyHandler(new RedisPolicyClient(), ['ttl' => static fn () => throw new LogicException('unused')]);
        $this->target('timestamp');
        self::assertFalse($handler->updateTimestamp('id', ''));
        self::assertSame([['destroy', ['id']]], $this->events());
        $this->native();
    }

    public function testTimestampRetainsTheClientReturnContract()
    {
        $client = new RedisPolicyClient();
        $client->responses['expire'] = 0;
        $handler = new RedisPolicyHandler($client, ['ttl' => static fn () => 21]);
        $this->target('timestamp');
        self::assertFalse($handler->updateTimestamp('id', 'body'));
        self::assertSame([['expire', ['sf_sid', 21]]], $this->events());
        $this->native();
    }

    public function testPredisClearContinuesAfterEmptyBatchAndUsesCurrentPrefix()
    {
        $client = new RedisPolicyClient();
        $batches = [[7, []], ['9', ['one']], ['0', ['two']]];
        $client->responses['scan'] = static function () use (&$batches) { return array_shift($batches); };
        $handler = new RedisPolicyHandler($client, ['prefix' => 'before']);
        $client->responses['del'] = static function () use ($handler) {
            (new ReflectionProperty(RedisSessionHandler::class, 'prefix'))->setValue($handler, 'after');

            return false;
        };
        $this->target('clear');
        $handler->clear();
        self::assertSame([['scan', [0, 'MATCH', 'before*', 'COUNT', 1000]], ['scan', [7, 'MATCH', 'before*', 'COUNT', 1000]], ['del', [['one']]], ['scan', ['9', 'MATCH', 'after*', 'COUNT', 1000]], ['del', [['two']]]], $this->events());
        $this->native();
    }

    public function testClearStopsAtDeleteFailure()
    {
        $client = new RedisPolicyClient();
        $client->responses['scan'] = [7, ['one']];
        $client->responses['del'] = static fn () => throw new LogicException('delete failed');
        $handler = new RedisPolicyHandler($client);
        $this->target('clear');
        try {
            $handler->clear();
            self::fail('Expected failure.');
        } catch (LogicException $error) {
            self::assertSame('delete failed', $error->getMessage());
        }
        self::assertSame(['scan', 'del'], array_column($this->events(), 0));
        $this->native();
    }

    public function testShutdownOnlyResetsClientsThatSupportReset()
    {
        $client = new RedisPolicyResetClient();
        $handler = new RedisPolicyHandler($client);
        $this->target('shutdown');
        $handler->shutdown();
        self::assertSame([['reset', []]], $this->events());
        $this->native();
        $handler = new RedisPolicyHandler(new RedisPolicyClient());
        $GLOBALS['redis_policy']['events'] = [];
        $handler->shutdown();
        self::assertSame([], $this->events());
    }

    public function testUnlinkStrictFalseFallbackIsSharedAcrossInstances()
    {
        $client = new RedisPolicyClient();
        $client->responses['unlink'] = 0;
        $handler = new RedisPolicyHandler($client);
        $this->target('destroy');
        self::assertTrue($handler->destroyRaw('one'));
        self::assertSame([['unlink', ['sf_sone']]], $this->events());
        $client->responses['unlink'] = false;
        self::assertTrue($handler->destroyRaw('two'));
        self::assertSame(['unlink', 'unlink', 'del'], array_column($this->events(), 0));
        $this->native();
        $other = new RedisPolicyHandler(new RedisPolicyClient());
        $GLOBALS['redis_policy']['events'] = [];
        self::assertTrue($other->destroyRaw('three'));
        self::assertSame([['del', ['sf_sthree']]], $this->events());
    }

    private function target(string $suffix): void
    {
        $GLOBALS['redis_policy'] = ['events' => [], 'target' => 'symfony_rust_redis_handler_'.$suffix, 'observed' => false];
    }

    private function events(): array
    {
        return $GLOBALS['redis_policy']['events'];
    }

    private function native(): void
    {
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['redis_policy']['observed']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['redis_policy']['sensitive'] ?? false);
    }
}
