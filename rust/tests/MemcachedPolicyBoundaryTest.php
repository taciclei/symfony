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
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MemcachedSessionHandler;

require_once __DIR__.'/Fixtures/MemcachedPolicyFunctions.php';

final class MemcachedPolicyBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['memcached_policy'] = ['events' => [], 'time' => 1700000000, 'target' => '', 'observed' => false];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['memcached_policy']);
    }

    public static function provideOptions(): array
    {
        return [[[], null, 'sf2s'], [['expiretime' => 0, 'ttl' => 9], 0, 'sf2s'], [['expiretime' => null, 'ttl' => 9, 'prefix' => null], 9, 'sf2s'], [['expiretime' => '12', 'ttl' => 17, 'prefix' => 21], 12, '21']];
    }

    #[DataProvider('provideOptions')]
    public function testOptionsKeepExpiretimePrecedenceAndNullDefaults(array $options, ?int $ttl, string $prefix)
    {
        $handler = new MemcachedPolicyHandler(new MemcachedPolicyClient(), $options);
        self::assertSame($ttl, (new ReflectionProperty(MemcachedSessionHandler::class, 'ttl'))->getValue($handler));
        self::assertSame($prefix, (new ReflectionProperty(MemcachedSessionHandler::class, 'prefix'))->getValue($handler));
    }

    public function testConstructorUsesTheNativePathAndScopedStringConversion()
    {
        $this->target('construct');
        $handler = new MemcachedPolicyHandler(new MemcachedPolicyClient(), ['prefix' => new MemcachedPolicyPrefix()]);
        self::assertSame('converted', (new ReflectionProperty(MemcachedSessionHandler::class, 'prefix'))->getValue($handler));
        $this->native();
    }

    public function testInvalidOptionsKeepTheirOrderBeforePropertyWrites()
    {
        $client = new MemcachedPolicyClient();
        $handler = (new ReflectionClass(MemcachedPolicyHandler::class))->newInstanceWithoutConstructor();
        try {
            $handler->__construct($client, ['ttl' => [], 'z' => true, 4 => false, 'a' => null]);
            self::fail('Expected invalid options.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The following options are not supported "z, 4, a".', $error->getMessage());
        }
        self::assertSame($client, (new ReflectionProperty(MemcachedSessionHandler::class, 'memcached'))->getValue($handler));
        self::assertFalse((new ReflectionProperty(MemcachedSessionHandler::class, 'ttl'))->isInitialized($handler));
    }

    public function testPrefixFailureRetainsTheAssignedTtl()
    {
        $handler = (new ReflectionClass(MemcachedPolicyHandler::class))->newInstanceWithoutConstructor();
        try {
            $handler->__construct(new MemcachedPolicyClient(), ['ttl' => 19, 'prefix' => []]);
            self::fail('Expected invalid prefix.');
        } catch (TypeError) {
        }
        self::assertSame(19, (new ReflectionProperty(MemcachedSessionHandler::class, 'ttl'))->getValue($handler));
    }

    public static function provideReads(): array
    {
        return [[false, Memcached::RES_NOTFOUND, '', true], [false, Memcached::RES_CONNECTION_FAILURE, false, true], [null, 3, '', false], [0, 3, '', false], ['0', 3, '', false], ['', 3, '', false], ['body', 3, 'body', false], [21, 3, '21', false]];
    }

    #[DataProvider('provideReads')]
    public function testReadOnlyConsultsStatusForStrictFalse(mixed $data, int $code, string|false $expected, bool $consulted)
    {
        $client = new MemcachedPolicyClient();
        $client->responses = ['get' => $data, 'code' => $code];
        $handler = new MemcachedPolicyHandler($client, ['prefix' => "p\0"]);
        $this->target('read');
        self::assertSame($expected, $handler->readRaw("id\xff"));
        self::assertSame($consulted ? [['get', ["p\0id\xff"]], ['code', []]] : [['get', ["p\0id\xff"]]], $this->events());
        $this->native();
    }

    public static function provideTtls(): array
    {
        return [[-9, -9, false], [0, 0, false], [2592000, 2592000, false], [2592001, 1702592001, true], ['2592001', 1702592001, true], [2592001.0, 1702592001, true], [\PHP_INT_MAX, 2147483647, true], [\PHP_INT_MIN, \PHP_INT_MIN, false], [null, null, false]];
    }

    #[DataProvider('provideTtls')]
    public function testTtlThresholdOverflowAndIniFallback(mixed $input, ?int $expected, bool $clock)
    {
        $handler = new MemcachedPolicyHandler(new MemcachedPolicyClient(), ['ttl' => static fn () => $input]);
        $this->target('ttl');
        self::assertSame($expected ?? (int) ini_get('session.gc_maxlifetime'), $handler->ttlRaw());
        self::assertSame($clock ? [['clock', []]] : [], $this->events());
        if ($clock) {
            $this->native();
        }
    }

    public function testTtlReadsTheClockForEachOperation()
    {
        $client = new MemcachedPolicyClient();
        $client->responses = ['set' => true, 'touch' => false];
        $handler = new MemcachedPolicyHandler($client, ['ttl' => static fn () => 2592001]);
        $this->target('ttl');
        self::assertTrue($handler->writeRaw('id', 'body'));
        $GLOBALS['memcached_policy']['time'] = 1700000007;
        self::assertTrue($handler->updateTimestamp('id', 'body'));
        self::assertSame([['clock', []], ['set', ['sf2sid', 'body', 1702592001]], ['clock', []], ['touch', ['sf2sid', 1702592008]]], $this->events());
        $this->native();
    }

    public function testClockFailureStopsBeforeTheClientWrite()
    {
        $handler = new MemcachedPolicyHandler(new MemcachedPolicyClient(), ['ttl' => 2592001]);
        $this->target('ttl');
        $GLOBALS['memcached_policy']['time'] = static fn () => throw new LogicException('clock failed');
        try {
            $handler->writeRaw('id', 'body');
            self::fail('Expected clock failure.');
        } catch (LogicException $error) {
            self::assertSame('clock failed', $error->getMessage());
        }
        self::assertSame([['clock', []]], $this->events());
        $this->native();
    }

    public function testNegativeClockIsNotClampedToZero()
    {
        $GLOBALS['memcached_policy']['time'] = -2000000000;
        $handler = new MemcachedPolicyHandler(new MemcachedPolicyClient(), ['ttl' => 2592001]);
        self::assertSame(-1997407999, $handler->ttlRaw());
    }

    public function testEmptyTimestampUsesTheVirtualDestroyBeforeTtl()
    {
        $handler = new MemcachedPolicyHandler(new MemcachedPolicyClient(), ['ttl' => static fn () => throw new LogicException('unused')]);
        $this->target('timestamp');
        self::assertFalse($handler->updateTimestamp('id', ''));
        self::assertSame([['destroy', ['id']]], $this->events());
        $this->native();
    }

    public function testTimestampIgnoresAFalseTouchResult()
    {
        $client = new MemcachedPolicyClient();
        $client->responses['touch'] = false;
        $handler = new MemcachedPolicyHandler($client, ['ttl' => 19]);
        $this->target('timestamp');
        self::assertTrue($handler->updateTimestamp('id', 'body'));
        self::assertSame([['touch', ['sf2sid', 19]]], $this->events());
        $this->native();
    }

    public static function provideDeletes(): array
    {
        return [[true, 3, true, false], [false, Memcached::RES_NOTFOUND, true, true], [false, Memcached::RES_CONNECTION_FAILURE, false, true]];
    }

    #[DataProvider('provideDeletes')]
    public function testDeleteOnlyConsultsStatusAfterFailure(bool $deleted, int $code, bool $expected, bool $consulted)
    {
        $client = new MemcachedPolicyClient();
        $client->responses = ['delete' => $deleted, 'code' => $code];
        $handler = new MemcachedPolicyHandler($client);
        $this->target('destroy');
        self::assertSame($expected, $handler->destroyRaw('id'));
        self::assertSame($consulted ? [['delete', ['sf2sid']], ['code', []]] : [['delete', ['sf2sid']]], $this->events());
        $this->native();
    }

    private function target(string $suffix): void
    {
        $GLOBALS['memcached_policy']['events'] = [];
        $GLOBALS['memcached_policy']['target'] = 'symfony_rust_memcached_handler_'.$suffix;
    }

    private function events(): array
    {
        return $GLOBALS['memcached_policy']['events'];
    }

    private function native(): void
    {
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['memcached_policy']['observed']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['memcached_policy']['sensitive'] ?? false);
    }
}
