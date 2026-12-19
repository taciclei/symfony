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

require_once __DIR__.'/Fixtures/PdoStatementClient.php';

final class PdoStatementBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['pdo_statement'] = ['events' => [], 'observed' => [], 'sensitive' => true];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pdo_statement']);
    }

    public static function provideSingleStatements(): iterable
    {
        foreach (['insert', 'update'] as $operation) {
            foreach (['mysql', 'pgsql', 'sqlite', 'oci', 'sqlsrv', 'unknown', 'OCI'] as $driver) {
                yield [$operation, $driver];
            }
        }
    }

    #[DataProvider('provideSingleStatements')]
    public function testInsertUpdateSqlStreamsAndBindings(string $operation, string $driver)
    {
        $client = new PdoSqlClient($driver);
        $handler = $this->handler($client);
        $before = time();
        $statement = $this->invoke($handler, $operation, "id\0\xff", "data\0\xff", -7);
        $after = time();
        self::assertSame($client->statements[0], $statement);
        $sql = 'insert' === $operation ? 'INSERT INTO tenant (sid, payload, expires, touched) VALUES (:id, '.('oci' === $driver ? 'EMPTY_BLOB()' : ':data').', :expiry, :time)' : 'UPDATE tenant SET payload = '.('oci' === $driver ? 'EMPTY_BLOB()' : ':data').', expires = :expiry, touched = :time WHERE sid = :id';
        if ('oci' === $driver) {
            $sql .= ' RETURNING payload into :data';
        }
        self::assertSame($sql, $statement->query);
        self::assertSame([':id' => PDO::PARAM_STR, ':data' => PDO::PARAM_LOB, ':expiry' => PDO::PARAM_INT, ':time' => PDO::PARAM_INT], $statement->types);
        self::assertSame("id\0\xff", $statement->bindings[':id']);
        $data = $statement->bindings[':data'];
        self::assertSame(in_array($driver, ['oci', 'sqlsrv'], true), is_resource($data));
        if (is_resource($data)) {
            self::assertSame(0, ftell($data));
            self::assertSame("data\0\xff", stream_get_contents($data));
        } else {
            self::assertSame("data\0\xff", $data);
        }
        self::assertGreaterThanOrEqual($before - 7, $statement->bindings[':expiry']);
        self::assertLessThanOrEqual($after - 7, $statement->bindings[':expiry']);
        self::assertGreaterThanOrEqual($before, $statement->bindings[':time']);
        self::assertLessThanOrEqual($after, $statement->bindings[':time']);
        self::assertSame([['prepare', $sql], ['reference', ':id', PDO::PARAM_STR], ['reference', ':data', PDO::PARAM_LOB], ['value', ':expiry', PDO::PARAM_INT], ['value', ':time', PDO::PARAM_INT]], $GLOBALS['pdo_statement']['events']);
        $this->native([$operation]);
    }

    public static function provideMerges(): array
    {
        return [['mysql', '1', 'mysql'], ['sqlite', '1', 'sqlite'], ['sqlsrv', '9.9', null], ['sqlsrv', '10', 'sqlsrv'], ['sqlsrv', '10RC1', null], ['pgsql', '9.4.99', null], ['pgsql', '9.5', 'pgsql'], ['pgsql', '9.5beta1', null], ['pgsql', '16.1', 'pgsql'], ['oci', '99', null], ['unknown', '99', null]];
    }

    #[DataProvider('provideMerges')]
    public function testMergeVersionsSqlAndReferenceIdentity(string $driver, string $version, ?string $supported)
    {
        $client = new PdoSqlClient($driver, $version);
        $handler = $this->handler($client);
        $this->magic($handler, 'driver', $driver);
        $before = time();
        $statement = $this->invoke($handler, 'merge', 'id', "binary\0\xff", 120);
        $after = time();
        if (null === $supported) {
            self::assertNull($statement);
            self::assertSame([], $client->statements);
            self::assertSame(in_array($driver, ['sqlsrv', 'pgsql'], true), in_array(['version'], $GLOBALS['pdo_statement']['events'], true));
            $this->native(['merge']);

            return;
        }
        $prefix = 'INSERT INTO tenant (sid, payload, expires, touched) VALUES (:id, :data, :expiry, :time)';
        $sql = match ($supported) {
            'mysql' => $prefix.' ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires = VALUES(expires), touched = VALUES(touched)',
            'sqlite' => 'INSERT OR REPLACE INTO tenant (sid, payload, expires, touched) VALUES (:id, :data, :expiry, :time)',
            'pgsql' => $prefix.' ON CONFLICT (sid) DO UPDATE SET (payload, expires, touched) = (EXCLUDED.payload, EXCLUDED.expires, EXCLUDED.touched)',
            'sqlsrv' => 'MERGE INTO tenant WITH (HOLDLOCK) USING (SELECT 1 AS dummy) AS src ON (sid = ?) WHEN NOT MATCHED THEN INSERT (sid, payload, expires, touched) VALUES (?, ?, ?, ?) WHEN MATCHED THEN UPDATE SET payload = ?, expires = ?, touched = ?;',
        };
        self::assertSame($sql, $statement->query);
        $positional = 'sqlsrv' === $driver;
        self::assertSame($positional ? [1 => PDO::PARAM_STR, 2 => PDO::PARAM_STR, 3 => PDO::PARAM_LOB, 4 => PDO::PARAM_INT, 5 => PDO::PARAM_INT, 6 => PDO::PARAM_LOB, 7 => PDO::PARAM_INT, 8 => PDO::PARAM_INT] : [':id' => PDO::PARAM_STR, ':data' => PDO::PARAM_LOB, ':expiry' => PDO::PARAM_INT, ':time' => PDO::PARAM_INT], $statement->types);
        self::assertSame('id', $statement->bindings[$positional ? 1 : ':id']);
        if ($positional) {
            self::assertIsResource($statement->bindings[3]);
            self::assertSame($statement->bindings[3], $statement->bindings[6]);
            self::assertSame(0, ftell($statement->bindings[3]));
            self::assertSame("binary\0\xff", stream_get_contents($statement->bindings[3]));
            $statement->bindings[1] = 'changed';
            self::assertSame('changed', $statement->bindings[2]);
        } else {
            self::assertSame("binary\0\xff", $statement->bindings[':data']);
        }
        foreach ($positional ? [4, 7] : [':expiry'] as $parameter) {
            self::assertGreaterThanOrEqual($before + 120, $statement->bindings[$parameter]);
            self::assertLessThanOrEqual($after + 120, $statement->bindings[$parameter]);
        }
        foreach ($positional ? [5, 8] : [':time'] as $parameter) {
            self::assertGreaterThanOrEqual($before, $statement->bindings[$parameter]);
            self::assertLessThanOrEqual($after, $statement->bindings[$parameter]);
        }
        $this->native(['merge']);
    }

    public static function provideDriverChanges(): array
    {
        return [['mysql', 'sqlsrv'], ['sqlsrv', 'mysql']];
    }

    #[DataProvider('provideDriverChanges')]
    public function testMergeBindingDriverIsReadAfterPrepare(string $initial, string $replacement)
    {
        $client = new PdoSqlClient($initial);
        $handler = $this->handler($client);
        $client->actions['prepare'] = function () use ($handler, $replacement) { $this->write($handler, 'driver', $replacement); };
        $statement = $this->invoke($handler, 'merge', 'id', 'payload', 2);
        self::assertStringStartsWith('mysql' === $initial ? 'INSERT INTO' : 'MERGE INTO', $statement->query);
        self::assertSame('sqlsrv' === $replacement ? [1, 2, 3, 4, 5, 6, 7, 8] : [':id', ':data', ':expiry', ':time'], array_keys($statement->bindings));
        self::assertSame('sqlsrv' === $replacement, is_resource($statement->bindings['sqlsrv' === $replacement ? 3 : ':data']));
        $this->native(['merge']);
    }

    public static function provideFailures(): array
    {
        return [['insert', 'prepare'], ['update', 'reference'], ['merge', 'value']];
    }

    #[DataProvider('provideFailures')]
    public function testFailureLeavesOnlyEarlierBindings(string $operation, string $stage)
    {
        $client = new PdoSqlClient('sqlite');
        $failure = new PDOException('binding failed');
        $client->actions[$stage] = static fn () => throw $failure;
        $handler = $this->handler($client);
        try {
            $this->invoke($handler, $operation, 'id', 'data', 2);
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        $statement = $client->statements[0] ?? null;
        self::assertSame('value' === $stage ? [':id' => 'id', ':data' => 'data'] : [], $statement?->bindings ?? []);
        $this->native([$operation]);
    }

    public function testSqliteStatementsRetainBindingsAndPersistBinaryData()
    {
        $client = new PDO('sqlite::memory:');
        $handler = new PdoSessionHandler($client);
        $handler->createTable();
        $insert = $this->invoke($handler, 'insert', 'id', "first\0\xff", 60);
        gc_collect_cycles();
        self::assertTrue($insert->execute());
        self::assertSame("first\0\xff", $client->query('SELECT sess_data FROM sessions')->fetchColumn());
        $update = $this->invoke($handler, 'update', 'id', "second\0\xff", 60);
        gc_collect_cycles();
        self::assertTrue($update->execute());
        $merge = $this->invoke($handler, 'merge', 'id', "last\0\xff", 60);
        gc_collect_cycles();
        self::assertTrue($merge->execute());
        self::assertSame([['id', "last\0\xff"]], $client->query('SELECT sess_id, sess_data FROM sessions')->fetchAll(PDO::FETCH_NUM));
    }

    private function handler(PdoSqlClient $client): PdoSqlHandler
    {
        return new PdoSqlHandler($client, ['db_table' => 'tenant', 'db_id_col' => 'sid', 'db_data_col' => 'payload', 'db_lifetime_col' => 'expires', 'db_time_col' => 'touched']);
    }

    private function invoke(PdoSessionHandler $handler, string $operation, string $id, string $data, int $lifetime): ?PDOStatement
    {
        return new ReflectionMethod(PdoSessionHandler::class, 'get'.ucfirst($operation).'Statement')->invoke($handler, $id, $data, $lifetime);
    }

    private function write(PdoSessionHandler $handler, string $property, mixed $value): void
    {
        new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
    }

    private function magic(PdoSqlHandler $handler, string $name, mixed $value): void
    {
        Closure::bind(static function () use ($handler, $name) { unset($handler->$name); }, null, PdoSessionHandler::class)();
        $handler->values[$name] = $value;
    }

    private function native(array $operations): void
    {
        $expected = extension_loaded('symfony_rust') ? $operations : [];
        $actual = array_keys($GLOBALS['pdo_statement']['observed']);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
        self::assertTrue($GLOBALS['pdo_statement']['sensitive']);
    }
}
