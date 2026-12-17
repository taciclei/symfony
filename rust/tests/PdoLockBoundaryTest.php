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
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

require_once __DIR__.'/Fixtures/PdoLockClient.php';

final class PdoLockBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['pdo_lock'] = ['events' => [], 'observed' => [], 'sensitive' => true];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pdo_lock']);
    }

    public static function provideSelects(): iterable
    {
        foreach (['mysql', 'pgsql', 'oci', 'sqlite', 'sqlsrv', 'unknown'] as $driver) {
            foreach ([0, 1, 2] as $lock) {
                yield [$driver, $lock];
            }
        }
    }

    #[DataProvider('provideSelects')]
    public function testSelectCommandsAndTransactionState(string $driver, int $lock)
    {
        $client = new PdoLockClient($driver);
        $handler = new PdoLockHandler($client, ['lock_mode' => $lock, 'db_table' => "tenant\0\xff", 'db_id_col' => 'id"', 'db_data_col' => 'payload', 'db_lifetime_col' => 'expiry']);
        $this->magic($handler, 'dataCol', 'payload');
        $base = "SELECT payload, expiry FROM tenant\0\xff";
        $expected = $base.(2 === $lock && 'sqlsrv' === $driver ? ' WITH (UPDLOCK, ROWLOCK)' : '').' WHERE id" = :id'.(2 === $lock && in_array($driver, ['mysql', 'pgsql', 'oci'], true) ? ' FOR UPDATE' : '');
        try {
            $actual = $this->invoke($handler, 'getSelectSql');
            self::assertNotSame([2, 'unknown'], [$lock, $driver]);
            self::assertSame($expected, $actual);
        } catch (DomainException $error) {
            self::assertSame([2, 'unknown'], [$lock, $driver]);
            self::assertSame('Transactional locks are currently not implemented for PDO driver "unknown".', $error->getMessage());
        }
        self::assertSame(2 === $lock, $this->read($handler, 'inTransaction'));
        $events = 2 !== $lock ? [] : ('sqlite' === $driver ? [['exec', 'BEGIN IMMEDIATE TRANSACTION']] : ('mysql' === $driver ? [['exec', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], ['begin']] : [['begin']]));
        if ([2, 'unknown'] !== [$lock, $driver]) {
            $events[] = ['get', 'dataCol'];
        }
        self::assertSame($events, $GLOBALS['pdo_lock']['events']);
        $this->native(['select']);
    }

    public function testSelectReadsDriverAfterTransactionCallback()
    {
        $client = new PdoLockClient('mysql');
        $handler = new PdoLockHandler($client);
        $client->actions['begin'] = function () use ($handler) { $this->write($handler, 'driver', 'sqlsrv'); };
        self::assertSame('SELECT sess_data, sess_lifetime FROM sessions WITH (UPDLOCK, ROWLOCK) WHERE sess_id = :id', $this->invoke($handler, 'getSelectSql'));
        self::assertTrue($this->read($handler, 'inTransaction'));
        $this->native(['select']);
    }

    public function testSelectStopsBeforeFieldsWhenBeginFails()
    {
        $client = new PdoLockClient('pgsql');
        $handler = new PdoLockHandler($client);
        $failure = new PDOException('begin failed');
        $client->actions['begin'] = static fn () => throw $failure;
        $this->magic($handler, 'dataCol', 'payload');
        try {
            $this->invoke($handler, 'getSelectSql');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([['begin']], $GLOBALS['pdo_lock']['events']);
        self::assertFalse($this->read($handler, 'inTransaction'));
    }

    public function testActiveSelectDoesNotBeginAgain()
    {
        $client = new PdoLockClient('sqlite');
        $handler = new PdoLockHandler($client);
        $this->write($handler, 'inTransaction', true);
        self::assertSame('SELECT sess_data, sess_lifetime FROM sessions WHERE sess_id = :id', $this->invoke($handler, 'getSelectSql'));
        self::assertSame([], $GLOBALS['pdo_lock']['events']);
    }

    public static function provideKeys(): iterable
    {
        yield [str_repeat("\0", 8), 0];
        yield [str_repeat("\xff", 8), -1];
        yield ["\x01".str_repeat("\0", 7), 1];
        yield [str_repeat("\0", 7)."\x80", 4 === \PHP_INT_SIZE ? 0 : \PHP_INT_MIN];
        yield [str_repeat("\xff", 7)."\x7f", 4 === \PHP_INT_SIZE ? -1 : \PHP_INT_MAX];
        yield ['abcdefgh', 4 === \PHP_INT_SIZE ? 1684234849 : 7523094288207667809];
        yield ['abcdefghEXTRA', 4 === \PHP_INT_SIZE ? 1684234849 : 7523094288207667809];
    }

    #[DataProvider('provideKeys')]
    public function testSignedLittleEndianKey(string $id, int $expected)
    {
        $handler = new PdoSessionHandler(new PdoLockClient('pgsql'));
        self::assertSame($expected, $this->invoke($handler, 'convertStringToInt', $id));
        self::assertSame(extension_loaded('symfony_rust'), function_exists('symfony_rust_pdo_lock_integer'));
    }

    public static function provideAdvisory(): iterable
    {
        yield ['mysql', "id\0\xff".str_repeat('x', 80)];
        yield ['mysql', ''];
        yield ['mysql', '0'];
        yield ['pgsql', str_repeat("\xff", 8)];
        yield ['pgsql', 'abcdefgh'];
    }

    #[DataProvider('provideAdvisory')]
    public function testAdvisoryBindsAndReturnsUnexecutedRelease(string $driver, string $id)
    {
        $client = new PdoLockClient($driver);
        $handler = new PdoSessionHandler($client, ['lock_mode' => 1]);
        $release = $this->invoke($handler, 'doAdvisoryLock', $id);
        self::assertSame($client->statements[1], $release);
        if ('mysql' === $driver) {
            $acquire = 'SELECT GET_LOCK(:key, 50)';
            $unlock = 'DO RELEASE_LOCK(:key)';
            $values = [':key' => [substr($id, 0, 64), PDO::PARAM_STR]];
        } elseif (4 === \PHP_INT_SIZE) {
            $acquire = 'SELECT pg_advisory_lock(:key1, :key2)';
            $unlock = 'SELECT pg_advisory_unlock(:key1, :key2)';
            $values = [':key1' => [$this->invoke($handler, 'convertStringToInt', $id), PDO::PARAM_INT], ':key2' => [$this->invoke($handler, 'convertStringToInt', substr($id, 4, 4)), PDO::PARAM_INT]];
        } else {
            $acquire = 'SELECT pg_advisory_lock(:key)';
            $unlock = 'SELECT pg_advisory_unlock(:key)';
            $values = [':key' => [$this->invoke($handler, 'convertStringToInt', $id), PDO::PARAM_INT]];
        }
        self::assertSame($values, $client->statements[0]->values);
        self::assertSame($values, $release->values);
        $events = [['prepare', $acquire]];
        foreach ($values as $parameter => [$value, $type]) {
            $events[] = ['bind', $acquire, $parameter, $value, $type];
        }
        $events[] = ['execute', $acquire];
        $events[] = ['prepare', $unlock];
        foreach ($values as $parameter => [$value, $type]) {
            $events[] = ['bind', $unlock, $parameter, $value, $type];
        }
        self::assertSame($events, $GLOBALS['pdo_lock']['events']);
        self::assertFalse($this->read($handler, 'inTransaction'));
        $this->native(['advisory']);
    }

    public static function provideUnsupported(): array
    {
        return [['sqlite'], ['oci'], ['sqlsrv'], ['unknown']];
    }

    #[DataProvider('provideUnsupported')]
    public function testUnsupportedAdvisoryDoesNotCallPdo(string $driver)
    {
        $handler = new PdoLockHandler(new PdoLockClient($driver));
        $this->magic($handler, 'driver', $driver);
        try {
            $this->invoke($handler, 'doAdvisoryLock', 'abcdefgh');
            self::fail('Expected failure.');
        } catch (DomainException $error) {
            self::assertSame('sqlite' === $driver ? 'SQLite does not support advisory locks.' : 'Advisory locks are currently not implemented for PDO driver "'.$driver.'".', $error->getMessage());
        }
        self::assertSame(array_fill(0, 'sqlite' === $driver ? 1 : 2, ['get', 'driver']), $GLOBALS['pdo_lock']['events']);
        $this->native(['advisory']);
    }

    public static function provideFailures(): array
    {
        return [['prepare', 1], ['bind', 1], ['execute', 1], ['prepare', 2], ['bind', 2]];
    }

    #[DataProvider('provideFailures')]
    public function testAdvisoryFailureStopsAtOriginalOperation(string $operation, int $target)
    {
        $client = new PdoLockClient();
        $failure = new PDOException('lock failed');
        $count = 0;
        $client->actions[$operation] = static function () use (&$count, $target, $failure) {
            if ($target === ++$count) {
                throw $failure;
            }
        };
        $handler = new PdoSessionHandler($client);
        try {
            $this->invoke($handler, 'doAdvisoryLock', 'abcdefgh');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertCount(['prepare1' => 1, 'bind1' => 2, 'execute1' => 3, 'prepare2' => 4, 'bind2' => 5][$operation.$target], $GLOBALS['pdo_lock']['events']);
        self::assertSame([], $this->read($handler, 'unlockStatements'));
        $this->native(['advisory']);
    }

    public function testReadQueuesEachAdvisoryReleaseUntilClose()
    {
        $client = new PdoLockClient();
        $handler = new PdoSessionHandler($client, ['lock_mode' => 1]);
        self::assertSame('', $this->invoke($handler, 'doRead', 'first'));
        self::assertSame('', $this->invoke($handler, 'doRead', 'second'));
        self::assertSame([$client->statements[1], $client->statements[4]], $this->read($handler, 'unlockStatements'));
        $GLOBALS['pdo_lock']['events'] = [];
        self::assertTrue($handler->close());
        self::assertSame([['execute', 'DO RELEASE_LOCK(:key)'], ['execute', 'DO RELEASE_LOCK(:key)']], $GLOBALS['pdo_lock']['events']);
        self::assertSame([], $this->read($handler, 'unlockStatements'));
        $this->native(['advisory']);
    }

    public function testRealSqliteTransactionReadAndClose()
    {
        $client = new PDO('sqlite::memory:');
        $handler = new PdoSessionHandler($client, ['ttl' => 120]);
        $handler->createTable();
        $handler->write('id', "stored\0\xff");
        self::assertSame("stored\0\xff", $handler->read('id'));
        self::assertTrue($this->read($handler, 'inTransaction'));
        self::assertTrue($handler->close());
        self::assertFalse($this->read($handler, 'inTransaction'));
    }

    private function invoke(PdoSessionHandler $handler, string $method, mixed ...$arguments): mixed
    {
        return new ReflectionMethod(PdoSessionHandler::class, $method)->invoke($handler, ...$arguments);
    }

    private function read(PdoSessionHandler $handler, string $property): mixed
    {
        return new ReflectionProperty(PdoSessionHandler::class, $property)->getValue($handler);
    }

    private function write(PdoSessionHandler $handler, string $property, mixed $value): void
    {
        new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
    }

    private function magic(PdoLockHandler $handler, string $name, mixed $value): void
    {
        Closure::bind(static function () use ($handler, $name) { unset($handler->$name); }, null, PdoSessionHandler::class)();
        $handler->values[$name] = $value;
    }

    private function native(array $operations): void
    {
        $expected = extension_loaded('symfony_rust') ? $operations : [];
        $actual = array_keys($GLOBALS['pdo_lock']['observed']);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
        self::assertTrue($GLOBALS['pdo_lock']['sensitive']);
    }
}
