<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

require_once __DIR__.'/Fixtures/PdoSchemaObjects.php';

final class PdoSchemaBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['pdo_schema'] = ['events' => [], 'observed' => [], 'sensitive' => true, 'legacy' => false];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pdo_schema']);
    }

    public static function provideDrivers(): array
    {
        return [
            ['mysql', 'binary', 'blob', 'bigint', true, 'VARBINARY(128)', 'BLOB', 'BIGINT UNSIGNED', ' ENGINE = InnoDB'],
            ['sqlite', 'text', 'blob', 'integer', false, 'TEXT', 'BLOB', 'INTEGER', ''],
            ['pgsql', 'string', 'binary', 'bigint', false, 'VARCHAR(128)', 'BYTEA', 'BIGINT', ''],
            ['oci', 'string', 'blob', 'integer', false, 'VARCHAR2(128)', 'BLOB', 'INTEGER', ''],
            ['sqlsrv', 'string', 'blob', 'bigint', true, 'VARCHAR(128)', 'VARBINARY(MAX)', 'BIGINT', ''],
        ];
    }

    public static function provideSchemas(): iterable
    {
        foreach (self::provideDrivers() as $row) {
            foreach ([false, true] as $legacy) {
                if (!$legacy && !method_exists(Schema::class, 'edit')) {
                    continue;
                }
                yield [$legacy, ...array_slice($row, 0, 5)];
            }
        }
    }

    #[DataProvider('provideSchemas')]
    public function testBothDoctrinePathsPreserveColumnPolicy(bool $legacy, string $driver, string $idType, string $dataType, string $timeType, bool $unsigned)
    {
        $GLOBALS['pdo_schema']['legacy'] = $legacy;
        $handler = $this->handler($driver);
        $this->unset($handler, 'idCol');
        $handler->values['idCol'] = 'sid';
        $schema = new PdoSchemaSchema();
        $actual = $handler->configureSchema($schema);
        self::assertSame($legacy, $actual === $schema);
        $table = $actual->getTable('tenant');
        self::assertSame(['sid', 'payload', 'expires', 'touched'], array_map(static fn ($column) => $column->getName(), array_values($table->getColumns())));
        self::assertSame([$idType, $dataType, $timeType, $timeType], array_map(static fn ($column) => Type::lookupName($column->getType()), array_values($table->getColumns())));
        self::assertSame('sqlite' === $driver ? null : 128, $table->getColumn('sid')->getLength());
        self::assertSame($unsigned, $table->getColumn('expires')->getUnsigned());
        self::assertSame($unsigned, $table->getColumn('touched')->getUnsigned());
        self::assertSame([true, true, true, true], array_map(static fn ($column) => $column->getNotnull(), array_values($table->getColumns())));
        self::assertSame(['sid'], $table->getPrimaryKey()->getColumns());
        self::assertSame(['expires'], $table->getIndex('expires_idx')->getColumns());
        self::assertSame((new Table('baseline'))->getOptions() + ('mysql' === $driver ? ['engine' => 'InnoDB'] : []), $table->getOptions());
        $this->native(['configure', $legacy ? 'legacy' : 'build']);
    }

    #[DataProvider('provideDrivers')]
    public function testCreateTableFramesExactDriverSql(string $driver, string $idType, string $dataType, string $timeType, bool $unsigned, string $idSql, string $dataSql, string $timeSql, string $suffix)
    {
        $handler = $this->handler($driver);
        $this->unset($handler, 'lifetimeCol');
        $handler->values['lifetimeCol'] = 'expires';
        $handler->createTable();
        $queries = array_values(array_filter($GLOBALS['pdo_schema']['events'], static fn ($event) => 'exec' === $event[0]));
        self::assertSame([
            ['exec', "CREATE TABLE tenant (sid $idSql NOT NULL PRIMARY KEY, payload $dataSql NOT NULL, expires $timeSql NOT NULL, touched $timeSql NOT NULL)$suffix"],
            ['exec', 'CREATE INDEX expires_idx ON tenant (expires)'],
        ], $queries);
        $this->native(['create', 'index']);
    }

    public function testExistingTableSkipsConnectionAndDatabaseCallback()
    {
        $handler = $this->handler('sqlite');
        $schema = new PdoSchemaSchema([new Table('tenant')]);
        self::assertSame($schema, $handler->configureSchema($schema, static fn () => throw new LogicException('not reached')));
        self::assertSame([['has', 'tenant']], $GLOBALS['pdo_schema']['events']);
        $this->native(['configure']);
    }

    public function testDifferentDatabaseReceivesBoundExecAndReturnsOriginalSchema()
    {
        $client = new PdoSchemaClient();
        $handler = new PdoSchemaHandler($client);
        $schema = new PdoSchemaSchema();
        self::assertSame($schema, $handler->configureSchema($schema, static function ($exec) use ($client) {
            self::assertSame($client, new ReflectionFunction($exec)->getClosureThis());
            self::assertSame(0, $exec('database-probe'));

            return '0';
        }));
        self::assertSame([], $schema->getTables());
        self::assertSame([['has', 'sessions'], ['connection'], ['exec', 'database-probe']], $GLOBALS['pdo_schema']['events']);
        $this->native(['configure']);
    }

    public function testDatabaseCallbackCanReplaceDriverBeforeConstruction()
    {
        $handler = $this->handler('mysql');
        $actual = $handler->configureSchema(new Schema(), static function () use ($handler) {
            new ReflectionProperty(PdoSessionHandler::class, 'driver')->setValue($handler, 'sqlite');

            return true;
        });
        self::assertSame('text', Type::lookupName($actual->getTable('tenant')->getColumn('sid')->getType()));
    }

    public static function provideUnsupported(): iterable
    {
        foreach (['createTable', 'buildSchemaTable', 'configureSchemaTable'] as $method) {
            if ('buildSchemaTable' === $method && !method_exists(Table::class, 'editor')) {
                continue;
            }
            foreach (['SQLITE', '0', "sqlite\0"] as $driver) {
                yield [$method, $driver];
            }
        }
    }

    #[DataProvider('provideUnsupported')]
    public function testUnsupportedDriverKeepsOriginalException(string $method, string $driver)
    {
        $handler = $this->handler($driver);
        $table = new Table('tenant');
        try {
            new ReflectionMethod(PdoSessionHandler::class, $method)->invokeArgs($handler, 'configureSchemaTable' === $method ? [$table] : []);
            self::fail('Expected unsupported driver.');
        } catch (DomainException $error) {
            self::assertSame('Creating the session table is currently not implemented for PDO driver "'.$driver.'".', $error->getMessage());
        }
        self::assertSame([], $table->getColumns());
    }

    public function testLegacyFailureRetainsEarlierColumns()
    {
        $handler = $this->handler('mysql');
        $table = new PdoSchemaTable('tenant');
        $failure = new LogicException('column failed');
        $table->column = static function ($name) use ($failure) { if ('expires' === $name) { throw $failure; } };
        try {
            new ReflectionMethod(PdoSessionHandler::class, 'configureSchemaTable')->invoke($handler, $table);
            self::fail('Expected failure.');
        } catch (LogicException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['sid', 'payload'], array_map(static fn ($column) => $column->getName(), array_values($table->getColumns())));
        self::assertSame((new Table('baseline'))->getOptions(), $table->getOptions());
        $this->native(['legacy']);
    }

    public static function provideCreateFailures(): array
    {
        return [[1, true], [2, true], [1, false], [2, false]];
    }

    #[DataProvider('provideCreateFailures')]
    public function testCreateFailurePreservesCatchScopeAndPartialSql(int $failAt, bool $pdoException)
    {
        $client = new PdoSchemaClient('mysql');
        $failure = $pdoException ? new PDOException('DDL failed') : new LogicException('DDL failed');
        $count = 0;
        $client->execute = static function () use (&$count, $failAt, $failure) {
            if ($failAt === ++$count) {
                throw $failure;
            }

            return false;
        };
        $handler = new PdoSchemaHandler($client);
        new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->setValue($handler, true);
        try {
            $handler->createTable();
            self::fail('Expected failure.');
        } catch (Throwable $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame($failAt, $count);
        self::assertSame(!$pdoException, new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler));
        self::assertSame($pdoException, in_array(['rollback'], $GLOBALS['pdo_schema']['events'], true));
    }

    public function testRealSqliteTableStoresBytesAndIndexesExpiry()
    {
        $pdo = new PDO('sqlite::memory:');
        $handler = new PdoSchemaHandler($pdo);
        $handler->createTable();
        $handler->write('id', "payload\0\xff");
        self::assertSame("payload\0\xff", $pdo->query('SELECT sess_data FROM sessions')->fetchColumn());
        self::assertSame(['sess_lifetime_idx', 'sqlite_autoindex_sessions_1'], array_column($pdo->query('PRAGMA index_list(sessions)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    }

    public function testCreateLazilyConnectsBeforeReadingDriver()
    {
        $handler = new PdoSchemaHandler('sqlite::memory:');
        $handler->createTable();
        $pdo = new ReflectionProperty(PdoSessionHandler::class, 'pdo')->getValue($handler);
        self::assertSame('sessions', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchColumn());
        self::assertSame([['connection']], $GLOBALS['pdo_schema']['events']);
        $this->native(['create']);
    }

    private function handler(string $driver): PdoSchemaHandler
    {
        return new PdoSchemaHandler(new PdoSchemaClient($driver), ['db_table' => 'tenant', 'db_id_col' => 'sid', 'db_data_col' => 'payload', 'db_lifetime_col' => 'expires', 'db_time_col' => 'touched']);
    }

    private function unset(PdoSchemaHandler $handler, string $property): void
    {
        Closure::bind(static function () use ($handler, $property) { unset($handler->$property); }, null, PdoSessionHandler::class)();
    }

    private function native(array $expected): void
    {
        $actual = array_keys($GLOBALS['pdo_schema']['observed']);
        sort($expected);
        sort($actual);
        self::assertSame(extension_loaded('symfony_rust') ? $expected : [], $actual);
        self::assertTrue($GLOBALS['pdo_schema']['sensitive']);
    }
}
