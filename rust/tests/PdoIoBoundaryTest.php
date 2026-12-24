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

require_once __DIR__.'/Fixtures/PdoIoClient.php';

final class PdoIoBoundaryTest extends TestCase
{
    private string $strict;

    protected function setUp(): void
    {
        $GLOBALS['pdo_io'] = ['events' => [], 'observed' => [], 'sensitive' => true];
        $this->strict = ini_get('session.use_strict_mode');
        ini_set('session.use_strict_mode', '0');
    }

    protected function tearDown(): void
    {
        ini_set('session.use_strict_mode', $this->strict);
        unset($GLOBALS['pdo_io']);
    }

    public static function provideWrites(): iterable
    {
        yield ['mysql', 0, null, ['prepare:merge', 'execute:merge']];
        yield ['pgsql', 1, null, ['prepare:update', 'execute:update', 'count']];
        yield ['pgsql', -1, null, ['prepare:update', 'execute:update', 'count']];
        yield ['pgsql', 0, null, ['prepare:update', 'execute:update', 'count', 'prepare:insert', 'execute:insert']];
        foreach (['23000', '23505', 23000, '23'] as $code) {
            yield ['pgsql', 0, $code, ['prepare:update', 'execute:update', 'count', 'prepare:insert', 'execute:insert', 'execute:update']];
        }
    }

    #[DataProvider('provideWrites')]
    public function testWriteSelectsMergeUpdateOrInsertRetry(string $driver, int $affected, mixed $code, array $events)
    {
        $client = new PdoIoClient($driver);
        $client->affected = $affected;
        if (null !== $code) {
            $client->actions['execute:insert'] = [new PdoIoFailure($code)];
        }
        $handler = new PdoSessionHandler($client, ['ttl' => static function () {
            pdo_io_event('ttl');

            return 19;
        }]);
        self::assertTrue($this->invoke($handler, 'doWrite', 'id', "data\0\xff"));
        self::assertSame(['ttl', ...$events], $this->events());
        self::assertSame('id', $client->statements[0]->bindings[':id']);
        self::assertSame("data\0\xff", $client->statements[0]->bindings[':data']);
        self::assertFalse($this->read($handler, 'inTransaction'));
        $this->native(null === $code ? ['ttl', 'write'] : ['retry', 'ttl', 'write']);
    }

    public static function provideWriteFailures(): array
    {
        return [['prepare:merge', true, 'mysql'], ['execute:merge', true, 'mysql'], ['execute:update', true, 'pgsql'], ['count', true, 'pgsql'], ['execute:insert', true, 'pgsql'], ['execute:insert', false, 'pgsql']];
    }

    #[DataProvider('provideWriteFailures')]
    public function testWriteOnlyRollsBackPdoFailures(string $stage, bool $pdo, string $driver)
    {
        $client = new PdoIoClient($driver);
        $failure = $pdo ? new PdoIoFailure('40001') : new LogicException('not SQL');
        $client->actions[$stage] = [$failure];
        $handler = new PdoSessionHandler($client, ['ttl' => 3]);
        $this->write($handler, 'inTransaction', true);
        try {
            $this->invoke($handler, 'doWrite', 'id', 'data');
            self::fail('Expected failure.');
        } catch (Throwable $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(!$pdo, $this->read($handler, 'inTransaction'));
        self::assertSame($pdo, in_array('rollback', $this->events(), true));
    }

    public function testFailedRetryRollsBackAndKeepsSecondException()
    {
        $client = new PdoIoClient();
        $failure = new PdoIoFailure('40001');
        $client->actions = ['execute:insert' => [new PdoIoFailure('23505')], 'execute:update' => [null, $failure]];
        $handler = new PdoSessionHandler($client, ['ttl' => 3]);
        $this->write($handler, 'inTransaction', true);
        try {
            $this->invoke($handler, 'doWrite', 'id', 'data');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['prepare:update', 'execute:update', 'count', 'prepare:insert', 'execute:insert', 'execute:update', 'rollback'], $this->events());
        self::assertFalse($this->read($handler, 'inTransaction'));
    }

    public function testTtlFailureStaysOutsideWriteRollback()
    {
        $failure = new PdoIoFailure('23505');
        $handler = new PdoSessionHandler(new PdoIoClient(), ['ttl' => static function () use ($failure) {
            pdo_io_event('ttl');
            throw $failure;
        }]);
        $this->write($handler, 'inTransaction', true);
        try {
            $this->invoke($handler, 'doWrite', 'id', 'data');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['ttl'], $this->events());
        self::assertTrue($this->read($handler, 'inTransaction'));
        $this->native(['ttl']);
    }

    public static function provideTtlValues(): array
    {
        return [[null], [false], ['17'], [0], [-9]];
    }

    #[DataProvider('provideTtlValues')]
    public function testTtlIsEvaluatedOnceAndOnlyNullUsesIni(mixed $ttl)
    {
        $client = new PdoIoClient('mysql');
        $calls = 0;
        $handler = new PdoSessionHandler($client, ['ttl' => static function () use ($ttl, &$calls) {
            ++$calls;

            return $ttl;
        }]);
        $before = time();
        self::assertTrue($this->invoke($handler, 'doWrite', 'id', 'data'));
        self::assertSame(1, $calls);
        $expected = (int) ($ttl ?? ini_get('session.gc_maxlifetime'));
        self::assertGreaterThanOrEqual($before + $expected, $client->statements[0]->bindings[':expiry']);
        self::assertLessThanOrEqual(time() + $expected, $client->statements[0]->bindings[':expiry']);
    }

    public static function provideReads(): array
    {
        return [[false, false], [false, true], [true, false]];
    }

    #[DataProvider('provideReads')]
    public function testReadReturnsBinaryStringOrStreamAndMarksExpired(bool $expired, bool $stream)
    {
        $client = new PdoIoClient();
        $data = "stored\0\xff";
        if ($stream) {
            $data = fopen('php://memory', 'r+');
            fwrite($data, "stored\0\xff");
            rewind($data);
        }
        $client->rows = [[[$data, time() + ($expired ? -10 : 120)]]];
        $handler = new PdoSessionHandler($client);
        self::assertSame($expired ? '' : "stored\0\xff", $this->invoke($handler, 'doRead', 'id'));
        self::assertSame($expired, $handler->isSessionExpired());
        self::assertSame('id', $client->statements[0]->bindings[':id'] ?? null);
        self::assertSame(['begin', 'prepare:select', 'execute:select', 'fetch'], $this->events());
        self::assertTrue($this->read($handler, 'inTransaction'));
        $this->native(['read']);
    }

    public static function provideEmptyReads(): array
    {
        return [['pgsql', 2, false, true], ['pgsql', 2, true, false], ['pgsql', 0, false, false], ['sqlite', 2, false, false]];
    }

    #[DataProvider('provideEmptyReads')]
    public function testEmptyReadOnlyInsertsForNonStrictTransactionalNonSqlite(string $driver, int $mode, bool $strict, bool $insert)
    {
        ini_set('session.use_strict_mode', $strict ? '1' : '0');
        $client = new PdoIoClient($driver);
        $handler = new PdoSessionHandler($client, ['lock_mode' => $mode]);
        self::assertSame('', $this->invoke($handler, 'doRead', 'id'));
        self::assertSame($insert, in_array('execute:insert', $this->events(), true));
        self::assertCount(1, array_filter($this->events(), static fn ($value) => 'execute:select' === $value));
        if ($insert) {
            self::assertSame('', $client->statements[1]->bindings[':data']);
        }
        $this->native(['read']);
    }

    public static function provideReadRetries(): array
    {
        return [['execute:insert'], ['prepare:insert']];
    }

    #[DataProvider('provideReadRetries')]
    public function testReadCollisionStartsNewTransactionBeforeReadingAgain(string $stage)
    {
        $client = new PdoIoClient();
        $client->rows = [[], [['concurrent', time() + 120]]];
        $client->actions[$stage] = [new PdoIoFailure('23505')];
        $handler = new PdoSessionHandler($client);
        self::assertSame('concurrent', $this->invoke($handler, 'doRead', 'id'));
        self::assertSame(['begin', 'prepare:select', 'execute:select', 'fetch', 'prepare:insert', ...('execute:insert' === $stage ? ['execute:insert'] : []), 'rollback', 'begin', 'execute:select', 'fetch'], $this->events());
        self::assertTrue($this->read($handler, 'inTransaction'));
        $this->native(['read', 'retry']);
    }

    public function testReadCollisionWithoutFollowingRowRollsBackAndFails()
    {
        $client = new PdoIoClient();
        $client->actions['execute:insert'] = [new PdoIoFailure('23505')];
        $handler = new PdoSessionHandler($client);
        try {
            $handler->read('id');
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Failed to read session: INSERT reported a duplicate id but next SELECT did not return any data.', $error->getMessage());
        }
        self::assertSame(['begin', 'prepare:select', 'execute:select', 'fetch', 'prepare:insert', 'execute:insert', 'rollback', 'begin', 'execute:select', 'fetch', 'rollback'], $this->events());
        self::assertFalse($this->read($handler, 'inTransaction'));
        $this->native(['read', 'retry']);
    }

    public function testPrepareCollisionCanAttemptAnotherInsertWhenNoStatementWasAssigned()
    {
        $client = new PdoIoClient();
        $client->actions['prepare:insert'] = [new PdoIoFailure('23000')];
        $handler = new PdoSessionHandler($client);
        self::assertSame('', $this->invoke($handler, 'doRead', 'id'));
        self::assertCount(2, array_filter($this->events(), static fn ($event) => 'prepare:insert' === $event));
        self::assertCount(1, array_filter($this->events(), static fn ($event) => 'execute:insert' === $event));
    }

    public function testPublicReadRollsBackPdoFailures()
    {
        $client = new PdoIoClient();
        $failure = new PdoIoFailure('40001');
        $client->actions['execute:insert'] = [$failure];
        $handler = new PdoSessionHandler($client);
        try {
            $handler->read('id');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame('rollback', end($GLOBALS['pdo_io']['events']));
        self::assertFalse($this->read($handler, 'inTransaction'));
    }

    public function testAdvisoryReadRetainsReleaseUntilClose()
    {
        $client = new PdoIoClient('mysql');
        $handler = new PdoSessionHandler($client, ['lock_mode' => 1]);
        self::assertSame('', $this->invoke($handler, 'doRead', 'id'));
        self::assertCount(1, $this->read($handler, 'unlockStatements'));
        self::assertNotContains('execute:release', $this->events());
        self::assertTrue($handler->close());
        self::assertSame('execute:release', end($GLOBALS['pdo_io']['events']));
        $this->native(['read']);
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

    private function events(): array
    {
        return $GLOBALS['pdo_io']['events'];
    }

    private function native(array $operations): void
    {
        $expected = extension_loaded('symfony_rust') ? $operations : [];
        $actual = array_keys($GLOBALS['pdo_io']['observed']);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
        self::assertTrue($GLOBALS['pdo_io']['sensitive']);
    }
}
