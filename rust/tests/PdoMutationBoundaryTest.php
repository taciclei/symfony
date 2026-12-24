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

require_once __DIR__.'/Fixtures/PdoMutationClient.php';

final class PdoMutationBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['pdo_mutation'] = ['events' => [], 'observed' => [], 'sensitive' => true];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pdo_mutation']);
    }

    public function testDestroyKeepsRawSqlBoundIdentifierAndFalseResults()
    {
        $client = new PdoMutationClient();
        $handler = new PdoMutationHandler($client);
        $this->field($handler, 'table', "table\0\xff");
        $this->field($handler, 'idCol', 'key');
        self::assertTrue($this->destroy($handler, "id\0\xff"));
        self::assertSame([['field', 'table'], ['field', 'idCol'], ['prepare', "DELETE FROM table\0\xff WHERE key = :id"], ['reference', ':id', PDO::PARAM_STR], ['execute']], $this->events());
        unset($handler);
        self::assertSame("id\0\xff", $client->statements[0]->values[':id']);
        $this->native(['execute', 'sql']);
    }

    public static function provideDestroyFailures(): iterable
    {
        foreach (['prepare', 'reference', 'execute'] as $stage) {
            yield [$stage, true];
            yield [$stage, false];
        }
    }

    #[DataProvider('provideDestroyFailures')]
    public function testDestroyOnlyRollsBackPdoFailures(string $stage, bool $pdo)
    {
        $client = new PdoMutationClient();
        $failure = $pdo ? new PDOException('SQL failed') : new LogicException('not SQL');
        $client->actions[$stage] = static fn () => throw $failure;
        $handler = new PdoMutationHandler($client);
        $this->set($handler, 'inTransaction', true);
        try {
            $this->destroy($handler, 'id');
            self::fail('Expected failure.');
        } catch (Throwable $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(!$pdo, $this->active($handler));
        self::assertSame($pdo, in_array(['rollback'], $this->events(), true));
    }

    public static function provideFieldScopes(): array
    {
        return [['destroy', true], ['destroy', false], ['timestamp', true], ['timestamp', false], ['clear', true], ['clear', false]];
    }

    #[DataProvider('provideFieldScopes')]
    public function testFieldFailuresKeepOriginalRollbackScope(string $operation, bool $pdo)
    {
        $failure = $pdo ? new PDOException('field failed') : new LogicException('field failed');
        $handler = new PdoMutationHandler(new PdoMutationClient());
        $this->field($handler, 'table', static fn () => throw $failure);
        $this->set($handler, 'inTransaction', true);
        try {
            match ($operation) {
                'destroy' => $this->destroy($handler, 'id'), 'timestamp' => $handler->updateTimestamp('id', 'data'), 'clear' => $handler->clear(),
            };
            self::fail('Expected failure.');
        } catch (Throwable $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(!$pdo || 'timestamp' !== $operation, $this->active($handler));
    }

    public static function provideTtls(): array
    {
        return [[null], [false], [0], [-9], ['17'], [23], [\PHP_INT_MAX], [\PHP_INT_MIN]];
    }

    #[DataProvider('provideTtls')]
    public function testTimestampUsesNullFallbackAndOrderedBindings(mixed $ttl)
    {
        $client = new PdoMutationClient();
        $handler = new PdoMutationHandler($client, ['ttl' => static function () use ($ttl) {
            pdo_mutation_event('ttl');

            return $ttl;
        }]);
        foreach (['table' => "table\0\xff", 'lifetimeCol' => 'expiry', 'timeCol' => 'updated', 'idCol' => 'key'] as $name => $value) {
            $this->field($handler, $name, $value);
        }
        $before = time();
        self::assertTrue($handler->updateTimestamp('id', 'data'));
        self::assertSame(['ttl', 'field', 'field', 'field', 'field', 'prepare', ':id', ':expiry', ':time', 'execute'], array_column($this->events(), 0));
        self::assertSame(['prepare', "UPDATE table\0\xff SET expiry = :expiry, updated = :time WHERE key = :id"], $this->events()[5]);
        self::assertSame([':id' => PDO::PARAM_STR, ':expiry' => PDO::PARAM_INT, ':time' => PDO::PARAM_INT], $client->statements[0]->types);
        self::assertSame('id', $client->statements[0]->values[':id']);
        self::assertGreaterThanOrEqual($before + (int) ($ttl ?? ini_get('session.gc_maxlifetime')), $client->statements[0]->values[':expiry']);
        self::assertLessThanOrEqual(time() + (int) ($ttl ?? ini_get('session.gc_maxlifetime')), $client->statements[0]->values[':expiry']);
        $this->native(['execute', 'expiry', 'sql', 'timestamp']);
    }

    public static function provideTimestampFailures(): iterable
    {
        foreach (['prepare', ':id', ':expiry', ':time', 'execute'] as $stage) {
            yield [$stage, true];
            yield [$stage, false];
        }
    }

    #[DataProvider('provideTimestampFailures')]
    public function testTimestampOnlyRollsBackPdoFailures(string $stage, bool $pdo)
    {
        $client = new PdoMutationClient();
        $failure = $pdo ? new PDOException('SQL failed') : new LogicException('not SQL');
        $client->actions[$stage] = static fn () => throw $failure;
        $handler = new PdoMutationHandler($client);
        $this->set($handler, 'inTransaction', true);
        try {
            $handler->updateTimestamp('id', 'data');
            self::fail('Expected failure.');
        } catch (Throwable $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(!$pdo, $this->active($handler));
        self::assertSame($pdo, in_array(['rollback'], $this->events(), true));
    }

    public function testTimestampTtlFailureStaysOutsideRollback()
    {
        $failure = new PDOException('ttl failed');
        $handler = new PdoMutationHandler(new PdoMutationClient(), ['ttl' => static function () use ($failure) {
            pdo_mutation_event('ttl');
            throw $failure;
        }]);
        $this->set($handler, 'inTransaction', true);
        try {
            $handler->updateTimestamp('id', 'data');
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertTrue($this->active($handler));
        self::assertSame([['ttl']], $this->events());
        $this->native(['expiry', 'timestamp']);
    }

    public static function provideDeleted(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('provideDeleted')]
    public function testEmptyTimestampReturnsVirtualDestroyWithoutEvaluatingTtl(bool $deleted)
    {
        $handler = new PdoMutationEmptyHandler(new PdoMutationClient(), ['ttl' => static fn () => throw new LogicException('unused ttl')]);
        $handler->deleted = $deleted;
        self::assertSame($deleted, $handler->updateTimestamp('id', ''));
        self::assertSame([['destroy', 'id']], $this->events());
        $this->native(['timestamp']);
    }

    public function testZeroStringTimestampStillUpdates()
    {
        $client = new PdoMutationClient();
        $handler = new PdoMutationEmptyHandler($client);
        self::assertTrue($handler->updateTimestamp('id', '0'));
        self::assertSame(['execute'], $this->events()[count($this->events()) - 1]);
    }

    public function testClearUsesVirtualConnectionBeforeReadingTable()
    {
        $first = new PdoMutationClient();
        $second = new PdoMutationClient();
        $handler = new PdoMutationHandler($first);
        $handler->connection = static fn () => $second;
        $this->field($handler, 'table', static function () use ($handler, $first) {
            new ReflectionProperty(PdoSessionHandler::class, 'pdo')->setValue($handler, $first);

            return "table\0\xff";
        });
        $this->set($handler, 'inTransaction', true);
        $called = [];
        $first->actions['exec'] = static function () use (&$called) { $called[] = 'first'; };
        $second->actions['exec'] = static function () use (&$called) { $called[] = 'second'; };
        $handler->clear();
        self::assertSame(['second'], $called);
        self::assertSame([['connection'], ['field', 'table'], ['exec', "DELETE FROM table\0\xff"]], $this->events());
        self::assertTrue($this->active($handler));
        $this->native(['sql']);
    }

    public static function provideClearFailures(): array
    {
        return [['connection'], ['exec']];
    }

    #[DataProvider('provideClearFailures')]
    public function testClearPropagatesFailuresWithoutRollback(string $stage)
    {
        $failure = new PDOException('clear failed');
        $client = new PdoMutationClient();
        $handler = new PdoMutationHandler($client);
        if ('connection' === $stage) {
            $handler->connection = static fn () => throw $failure;
        } else {
            $client->actions['exec'] = static fn () => throw $failure;
        }
        $this->set($handler, 'inTransaction', true);
        try {
            $handler->clear();
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertTrue($this->active($handler));
        self::assertNotContains(['rollback'], $this->events());
    }

    public function testDeferredCollectionKeepsSqlAndResetOrder()
    {
        $client = new PdoMutationClient();
        $handler = new PdoMutationHandler($client);
        $this->field($handler, 'table', "table\0\xff");
        $this->field($handler, 'lifetimeCol', 'expiry');
        self::assertSame(0, $handler->gc(60));
        self::assertTrue($handler->close());
        self::assertSame(['field', 'field', 'prepare', ':time', 'execute'], array_column($this->events(), 0));
        self::assertSame(['prepare', "DELETE FROM table\0\xff WHERE expiry < :time"], $this->events()[2]);
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'gcCalled')->getValue($handler));
        $this->native(['sql']);
    }

    public static function provideCollectionFields(): array
    {
        return [['table'], ['lifetimeCol']];
    }

    #[DataProvider('provideCollectionFields')]
    public function testCollectionResetsFlagBeforeFieldFailure(string $field)
    {
        $failure = new PDOException('field failed');
        $handler = new PdoMutationHandler(new PdoMutationClient());
        $this->field($handler, $field, static fn () => throw $failure);
        $handler->gc(60);
        try {
            $handler->close();
            self::fail('Expected failure.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse(new ReflectionProperty(PdoSessionHandler::class, 'gcCalled')->getValue($handler));
        self::assertNotContains(['rollback'], $this->events());
        $this->native(['sql']);
    }

    private function destroy(PdoSessionHandler $handler, string $id): bool
    {
        return new ReflectionMethod(PdoSessionHandler::class, 'doDestroy')->invoke($handler, $id);
    }

    private function field(PdoMutationHandler $handler, string $name, mixed $value): void
    {
        Closure::bind(static function () use ($handler, $name) { unset($handler->$name); }, null, PdoSessionHandler::class)();
        $handler->columns[$name] = $value;
    }

    private function set(PdoSessionHandler $handler, string $name, mixed $value): void
    {
        new ReflectionProperty(PdoSessionHandler::class, $name)->setValue($handler, $value);
    }

    private function active(PdoSessionHandler $handler): bool
    {
        return new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
    }

    private function events(): array
    {
        return $GLOBALS['pdo_mutation']['events'];
    }

    private function native(array $expected): void
    {
        $observed = array_keys($GLOBALS['pdo_mutation']['observed']);
        sort($observed);
        self::assertSame(extension_loaded('symfony_rust') ? $expected : [], $observed);
        self::assertTrue($GLOBALS['pdo_mutation']['sensitive']);
    }
}
