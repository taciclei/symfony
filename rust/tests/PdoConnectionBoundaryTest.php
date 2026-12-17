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

require_once __DIR__.'/Fixtures/PdoConnectionFunctions.php';

final class PdoConnectionBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['pdo_connection'] = ['events' => [], 'target' => '', 'observed' => false, 'sensitive' => null];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pdo_connection']);
    }

    public function testExistingConnectionChecksErrorModeBeforePublishingDriver()
    {
        $client = new PdoConnectionClient();
        $this->target('construct');
        $handler = new PdoConnectionHandler($client);
        self::assertSame($client, $handler->connection());
        self::assertSame('sqlite', $this->read($handler, 'driver'));
        self::assertFalse($this->read($handler, 'dsn'));
        self::assertSame([['attribute', [PDO::ATTR_ERRMODE]], ['attribute', [PDO::ATTR_DRIVER_NAME]]], $GLOBALS['pdo_connection']['events']);
        $this->native();
    }

    public static function provideModes(): array
    {
        return [[0], [1], ['2'], [true], [null]];
    }

    #[DataProvider('provideModes')]
    public function testErrorModeComparisonIsStrict(mixed $mode)
    {
        $client = new PdoConnectionClient();
        $client->mode = $mode;
        $handler = new ReflectionClass(PdoConnectionHandler::class)->newInstanceWithoutConstructor();
        try {
            $handler->__construct($client);
            self::fail('Expected error mode rejection.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('requires PDO error mode attribute', $error->getMessage());
        }
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'pdo')->isInitialized($handler));
        self::assertSame([['attribute', [PDO::ATTR_ERRMODE]]], $GLOBALS['pdo_connection']['events']);
    }

    public function testDriverFailureKeepsThePublishedPdo()
    {
        $client = new PdoConnectionClient();
        $failure = new LogicException('driver failed');
        $client->driver = static fn () => throw $failure;
        $handler = new ReflectionClass(PdoConnectionHandler::class)->newInstanceWithoutConstructor();
        try {
            $handler->__construct($client, ['db_table' => 'changed']);
            self::fail('Expected driver failure.');
        } catch (LogicException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame($client, $this->read($handler, 'pdo'));
        self::assertSame('sessions', $this->read($handler, 'table'));
    }

    public function testOptionsKeepTypedPublicationOrderAndUnknownKeys()
    {
        $handler = new PdoConnectionHandler(null, ['db_table' => 12, 'db_id_col' => 'id', 'db_data_col' => 'payload', 'db_lifetime_col' => 'expires', 'db_time_col' => 'updated', 'db_username' => 'user', 'db_password' => 'secret', 'db_connection_options' => [PDO::ATTR_TIMEOUT => 2], 'lock_mode' => '0', 'ttl' => '19', 'ignored' => true]);
        self::assertSame(['12', 'id', 'payload', 'expires', 'updated', 'user', 'secret', [PDO::ATTR_TIMEOUT => 2], 0, 19], array_map(fn ($name) => $this->read($handler, $name), ['table', 'idCol', 'dataCol', 'lifetimeCol', 'timeCol', 'username', 'password', 'connectionOptions', 'lockMode', 'ttl']));
    }

    public function testRepeatedConstructionRetainsNullDefaultsAndClearsTtl()
    {
        $handler = new PdoConnectionHandler(null, ['db_table' => 'retained', 'db_username' => 'retained-user', 'ttl' => 21]);
        $handler->__construct(null, ['db_table' => null, 'db_username' => null]);
        self::assertSame(['retained', 'retained-user', null], [$this->read($handler, 'table'), $this->read($handler, 'username'), $this->read($handler, 'ttl')]);
    }

    public function testInvalidOptionKeepsEarlierWrites()
    {
        $handler = new ReflectionClass(PdoConnectionHandler::class)->newInstanceWithoutConstructor();
        try {
            $handler->__construct('mysql://url-user:url-secret@localhost/db', ['db_table' => 'changed', 'db_id_col' => []]);
            self::fail('Expected typed option failure.');
        } catch (TypeError) {
        }
        self::assertSame(['mysql:host=localhost;dbname=db;', 'url-user', 'url-secret', 'changed', 'sess_id'], array_map(fn ($name) => $this->read($handler, $name), ['dsn', 'username', 'password', 'table', 'idCol']));
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'ttl')->isInitialized($handler));
    }

    public function testOptionsOverrideDecodedCredentials()
    {
        $handler = new PdoConnectionHandler('mysql://url%2Buser:url%00secret@localhost/db', ['db_username' => 'option-user', 'db_password' => '']);
        self::assertSame(['option-user', ''], [$this->read($handler, 'username'), $this->read($handler, 'password')]);
    }

    public static function provideUrls(): array
    {
        return [
            ['mysql://host:3306/db', 'mysql:host=host;port=3306;dbname=db;'],
            ['mysql://host/db?charset=utf8mb4&unix_socket=%2Ftmp%2Fmysql.sock', 'mysql:charset=utf8mb4;unix_socket=/tmp/mysql.sock;dbname=db;'],
            ['mysql://host?unix_socket=0&charset=0', 'mysql:charset=0;unix_socket=0;'],
            ['mysql://host/?charset=&unix_socket=', 'mysql:host=host;dbname=;'],
            ['mysql://host/db?charset=utf8%252Btest', 'mysql:charset=utf8+test;host=host;dbname=db;'],
            ['mysql2://host/one%2Ftwo', 'mysql:host=host;dbname=one/two;'],
            ['postgres://host:0/db', 'pgsql:host=host;port=0;dbname=db;'],
            ['postgresql://[::1]:5432/db', 'pgsql:host=[::1];port=5432;dbname=db;'],
            ['pgsql://0', 'pgsql:host=0;'],
            ['pdo-mysql://host/db', 'mysql:host=host;dbname=db;'],
            ['sqlite://localhost/:memory:', 'sqlite::memory:'],
            ['sqlite3:///relative.db', 'sqlite:relative.db'],
            ['sqlite:////var/db%00%FF', "sqlite:/var/db\0\xff"],
            ['sqlsrv://host:1433/db', 'sqlsrv:server=host,1433;Database=db'],
            ['mssql://host/db', 'sqlsrv:server=host;Database=db'],
            ['pdo-sqlsrv://host:0/', 'sqlsrv:server=host,0;Database='],
            ['mysql://host:99999/db', 'mysql://host:99999/db'],
        ];
    }

    #[DataProvider('provideUrls')]
    public function testUrlPolicyAndByteFraming(string $url, string $expected)
    {
        $this->target('dsn');
        $handler = new PdoConnectionHandler($url);
        self::assertSame($expected, $this->read($handler, 'dsn'));
        $this->native();
    }

    public static function provideUnsupportedSchemes(): array
    {
        return [['pdo-mysql2'], ['pdo-postgres'], ['MYSQL'], ['oracle'], ['pdo-sqlite3']];
    }

    #[DataProvider('provideUnsupportedSchemes')]
    public function testAliasesAreResolvedBeforePrefixRemoval(string $scheme)
    {
        $handler = new ReflectionClass(PdoConnectionHandler::class)->newInstanceWithoutConstructor();
        try {
            $handler->__construct($scheme.'://first:secret@host/db');
            self::fail('Expected unsupported scheme.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The scheme "'.$scheme.'" is not supported by the PdoSessionHandler URL configuration. Pass a PDO DSN directly.', $error->getMessage());
        }
        self::assertSame(['first', 'secret', false], [$this->read($handler, 'username'), $this->read($handler, 'password'), $this->read($handler, 'dsn')]);
    }

    public static function provideMissingSchemes(): array
    {
        return [['/relative'], ['pdo_mysql://host/db'], ['pdo_pgsql://host/db'], ['pdo_sqlite3:////absolute.db']];
    }

    #[DataProvider('provideMissingSchemes')]
    public function testMissingSchemeIsRejectedBeforeConnection(string $url)
    {
        $handler = new PdoConnectionHandler();
        $method = new ReflectionMethod(PdoSessionHandler::class, 'buildDsnFromUrl');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('URLs without scheme are not supported to configure the PdoSessionHandler.');
        $method->invoke($handler, $url);
    }

    public function testLazyConnectionUsesIniOnceAndKeepsIdentity()
    {
        $before = ini_set('session.save_path', 'sqlite::memory:');
        try {
            $handler = new PdoConnectionHandler('0');
            Closure::bind(static function ($handler) { unset($handler->pdo); }, null, PdoSessionHandler::class)($handler);
            $this->target('connection');
            $pdo = $handler->connection();
            self::assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
            self::assertSame($pdo, $handler->connection());
            $this->native();
        } finally {
            ini_set('session.save_path', $before);
        }
    }

    public function testOpenUsesSavePathAndResetsExpiredBeforeConnection()
    {
        $handler = new PdoConnectionHandler();
        new ReflectionProperty(PdoSessionHandler::class, 'sessionExpired')->setValue($handler, true);
        Closure::bind(static function ($handler) { unset($handler->pdo); }, null, PdoSessionHandler::class)($handler);
        $this->target('open');
        self::assertTrue($handler->open('sqlite::memory:', 'PDOID'));
        self::assertFalse($handler->isSessionExpired());
        self::assertSame('sqlite', $handler->connection()->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->native();
    }

    public function testOpenFailureStillResetsExpiredAndCanRecover()
    {
        $handler = new PdoConnectionHandler();
        new ReflectionProperty(PdoSessionHandler::class, 'sessionExpired')->setValue($handler, true);
        try {
            $handler->open('unknown-driver:missing', 'PDOID');
            self::fail('Expected failed connection.');
        } catch (PDOException) {
        }
        self::assertFalse($handler->isSessionExpired());
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'pdo')->isInitialized($handler));
        self::assertTrue($handler->open('sqlite::memory:', 'PDOID'));
    }

    private function read(PdoSessionHandler $handler, string $name): mixed
    {
        return new ReflectionProperty(PdoSessionHandler::class, $name)->getValue($handler);
    }

    private function target(string $suffix): void
    {
        $GLOBALS['pdo_connection']['target'] = 'symfony_rust_pdo_connection_'.$suffix;
    }

    private function native(): void
    {
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['pdo_connection']['observed']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['pdo_connection']['sensitive'] ?? false);
    }
}
