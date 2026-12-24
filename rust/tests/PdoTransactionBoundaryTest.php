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

require_once __DIR__.'/Fixtures/PdoTransactionClient.php';

final class PdoTransactionBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['pdo_transaction'] = ['events' => [], 'observed' => [], 'sensitive' => true];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pdo_transaction']);
    }

    public static function provideDrivers(): array
    {
        return [['sqlite'], ['mysql'], ['pgsql'], ['oci'], ['sqlsrv'], ['SQLITE'], ["sqlite\0"]];
    }

    #[DataProvider('provideDrivers')]
    public function testTransactionCommandsAndRepeatedGuards(string $driver)
    {
        $client = new PdoTransactionClient($driver);
        $handler = new PdoSessionHandler($client);
        $this->invoke($handler, 'commit');
        $this->invoke($handler, 'rollback');
        self::assertSame([], $this->events());
        $this->invoke($handler, 'beginTransaction');
        $this->invoke($handler, 'beginTransaction');
        self::assertTrue($this->read($handler, 'inTransaction'));
        $this->invoke($handler, 'commit');
        $this->invoke($handler, 'commit');
        self::assertFalse($this->read($handler, 'inTransaction'));
        $this->invoke($handler, 'beginTransaction');
        $this->invoke($handler, 'rollback');
        $this->invoke($handler, 'rollback');
        self::assertFalse($this->read($handler, 'inTransaction'));
        $begin = 'sqlite' === $driver ? [['exec', 'BEGIN IMMEDIATE TRANSACTION']] : ('mysql' === $driver ? [['exec', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], ['begin']] : [['begin']]);
        self::assertSame([...$begin, ['sqlite' === $driver ? 'exec' : 'commit', ...('sqlite' === $driver ? ['COMMIT'] : [])], ...$begin, ['sqlite' === $driver ? 'exec' : 'rollback', ...('sqlite' === $driver ? ['ROLLBACK'] : [])]], $this->events());
        $this->native(['begin', 'commit', 'finish', 'rollback']);
    }

    public static function provideBeginFailures(): array
    {
        return [['sqlite', 'BEGIN IMMEDIATE TRANSACTION'], ['mysql', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], ['mysql', 'begin'], ['pgsql', 'begin']];
    }

    #[DataProvider('provideBeginFailures')]
    public function testBeginFailureDoesNotPublishActiveState(string $driver, string $operation)
    {
        $client = new PdoTransactionClient($driver);
        $failure = new PDOException('begin failed');
        $client->actions[$operation] = static fn () => throw $failure;
        $handler = new PdoSessionHandler($client);
        try {
            $this->invoke($handler, 'beginTransaction');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse($this->read($handler, 'inTransaction'));
        $this->invoke($handler, 'rollback');
        self::assertNotContains(['rollback'], $this->events());
    }

    public static function provideCommitFailures(): array
    {
        return [['sqlite', true], ['pgsql', true], ['sqlite', false], ['pgsql', false]];
    }

    #[DataProvider('provideCommitFailures')]
    public function testCommitOnlyRollsBackPdoExceptions(string $driver, bool $pdoError)
    {
        $client = new PdoTransactionClient($driver);
        $failure = $pdoError ? new PDOException('commit failed') : new LogicException('commit failed');
        $client->actions['sqlite' === $driver ? 'COMMIT' : 'commit'] = static fn () => throw $failure;
        $handler = new PdoSessionHandler($client);
        $this->write($handler, 'inTransaction', true);
        try {
            $this->invoke($handler, 'commit');
            self::fail('Expected failure.');
        } catch (Throwable $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(!$pdoError, $this->read($handler, 'inTransaction'));
        $expected = [['sqlite' === $driver ? 'exec' : 'commit', ...('sqlite' === $driver ? ['COMMIT'] : [])]];
        if ($pdoError) {
            $expected[] = ['sqlite' === $driver ? 'exec' : 'rollback', ...('sqlite' === $driver ? ['ROLLBACK'] : [])];
        }
        self::assertSame($expected, $this->events());
    }

    public function testRollbackFailureSupersedesCommitFailureAndRetainsFlag()
    {
        $client = new PdoTransactionClient('pgsql');
        $commit = new PDOException('commit failed');
        $rollback = new PDOException('rollback failed');
        $client->actions = ['commit' => static fn () => throw $commit, 'rollback' => static fn () => throw $rollback];
        $handler = new PdoSessionHandler($client);
        $this->write($handler, 'inTransaction', true);
        try {
            $this->invoke($handler, 'commit');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($rollback, $error);
            self::assertNull($error->getPrevious());
        }
        self::assertTrue($this->read($handler, 'inTransaction'));
    }

    public function testFalseDriverResultsStillPublishState()
    {
        $client = new PdoTransactionClient('pgsql');
        $client->actions = array_fill_keys(['begin', 'commit', 'rollback'], static fn () => false);
        $handler = new PdoSessionHandler($client);
        $this->invoke($handler, 'beginTransaction');
        self::assertTrue($this->read($handler, 'inTransaction'));
        $this->invoke($handler, 'commit');
        self::assertFalse($this->read($handler, 'inTransaction'));
        $this->invoke($handler, 'beginTransaction');
        $this->invoke($handler, 'rollback');
        self::assertFalse($this->read($handler, 'inTransaction'));
    }

    public function testCloseCommitsThenDrainsReentrantUnlocksAndCollectsGarbage()
    {
        $client = new PdoTransactionClient('pgsql');
        $handler = new PdoSessionHandler($client);
        $last = new PdoTransactionStatement('last');
        $first = new PdoTransactionStatement('first', function () use ($handler, $last) {
            $this->write($handler, 'unlockStatements', [$last]);

            return false;
        });
        $this->write($handler, 'inTransaction', true);
        $this->write($handler, 'unlockStatements', [$first, new PdoTransactionStatement('discarded')]);
        self::assertSame(0, $handler->gc(19));
        self::assertTrue($handler->close());
        self::assertSame([['commit'], ['execute', 'first'], ['execute', 'last'], ['prepare', 'DELETE FROM sessions WHERE sess_lifetime < :time'], ['bind', ':time', 'clock', PDO::PARAM_INT], ['execute', 'gc']], $this->events());
        self::assertFalse($this->read($handler, 'gcCalled'));
        self::assertSame([], $this->read($handler, 'unlockStatements'));
        self::assertSame($client, $this->read($handler, 'pdo'));
        $this->native(['close', 'commit', 'finish']);
    }

    public function testFalseyUnlockStopsTraversalButStillClosesLazyConnection()
    {
        $handler = new PdoSessionHandler(new PdoTransactionClient());
        $remaining = new PdoTransactionStatement('remaining');
        $this->write($handler, 'unlockStatements', [0, $remaining]);
        $this->write($handler, 'dsn', '0');
        self::assertTrue($handler->close());
        self::assertSame([$remaining], $this->read($handler, 'unlockStatements'));
        self::assertSame([], $this->events());
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'pdo')->isInitialized($handler));
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'driver')->isInitialized($handler));
    }

    public static function provideCloseFailures(): array
    {
        return [['unlock'], ['prepare'], ['bind'], ['execute']];
    }

    #[DataProvider('provideCloseFailures')]
    public function testCloseFailureKeepsPartialStateAndConnection(string $stage)
    {
        $client = new PdoTransactionClient();
        $failure = new PDOException($stage.' failed');
        $throw = static fn () => throw $failure;
        $client->actions[$stage] = $throw;
        $handler = new PdoSessionHandler($client);
        $this->write($handler, 'dsn', null);
        $this->write($handler, 'unlockStatements', [new PdoTransactionStatement('first', 'unlock' === $stage ? $throw : null)]);
        $handler->gc(1);
        try {
            $handler->close();
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame('unlock' === $stage, $this->read($handler, 'gcCalled'));
        self::assertSame([], $this->read($handler, 'unlockStatements'));
        self::assertSame($client, $this->read($handler, 'pdo'));
    }

    public function testSqliteCommitRollbackAndDeferredGarbageCollection()
    {
        $pdo = new PDO('sqlite::memory:');
        $handler = new PdoSessionHandler($pdo);
        $handler->createTable();
        $this->invoke($handler, 'beginTransaction');
        $handler->write('committed', 'saved');
        $this->invoke($handler, 'commit');
        $this->invoke($handler, 'beginTransaction');
        $handler->write('rolled-back', 'lost');
        $this->invoke($handler, 'rollback');
        $pdo->exec("INSERT INTO sessions VALUES ('expired', 'old', 0, 0)");
        $handler->gc(1);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        $handler->close();
        self::assertSame([['committed', 'saved']], $pdo->query('SELECT sess_id, sess_data FROM sessions')->fetchAll(PDO::FETCH_NUM));
    }

    private function invoke(PdoSessionHandler $handler, string $method): void
    {
        new ReflectionMethod(PdoSessionHandler::class, $method)->invoke($handler);
    }

    private function read(PdoSessionHandler $handler, string $property): mixed
    {
        return new ReflectionProperty(PdoSessionHandler::class, $property)->getValue($handler);
    }

    private function write(PdoSessionHandler $handler, string $property, mixed $value): void
    {
        new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
    }

    private function events(): array
    {
        return $GLOBALS['pdo_transaction']['events'];
    }

    private function native(array $operations): void
    {
        $expected = extension_loaded('symfony_rust') ? $operations : [];
        $actual = array_keys($GLOBALS['pdo_transaction']['observed']);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
        self::assertTrue($GLOBALS['pdo_transaction']['sensitive']);
    }
}
