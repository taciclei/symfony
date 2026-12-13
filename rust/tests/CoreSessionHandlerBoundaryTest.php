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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\AbstractSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\ClearableSessionHandlerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\IdentityMarshaller;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MarshallingSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MigratingSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;

use function Symfony\Component\HttpFoundation\Session\Storage\Handler\core_handler_event;

require_once __DIR__.'/Fixtures/CoreSessionHandlerFunctions.php';

final class CoreSessionHandlerBoundaryTest extends TestCase
{
    private array $ini;

    protected function setUp(): void
    {
        $GLOBALS['core_handler_boundary'] = ['events' => [], 'hooks' => [], 'target' => '', 'observed' => false, 'generated' => 'generated'];
        foreach (['session.cache_limiter' => '', 'session.use_cookies' => '0', 'session.cache_expire' => '7'] as $name => $value) {
            $this->ini[$name] = ini_set($name, $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->ini as $name => $value) {
            ini_set($name, $value);
        }
        unset($GLOBALS['core_handler_boundary']);
    }

    public static function provideLimiters(): array
    {
        return [['', false, true], ['0', false, false], ['private', false, false], ['', true, false]];
    }

    #[DataProvider('provideLimiters')]
    public function testOpenPublishesNameBeforeHeadersAndOnlySendsTheMissingLimiter(string $limiter, bool $sent, bool $expected)
    {
        $handler = new CoreBoundaryHandler();
        $this->target('open');
        ini_set('session.cache_limiter', $limiter);
        $GLOBALS['core_handler_boundary']['headers'] = $sent;
        $GLOBALS['core_handler_boundary']['hooks']['headers'] = static function () use ($handler) {
            self::assertSame('NAME', (new ReflectionProperty(AbstractSessionHandler::class, 'sessionName'))->getValue($handler));
        };
        self::assertTrue($handler->open('/unused', 'NAME'));
        self::assertSame($expected ? [['headers', []], ['header', ['Cache-Control: max-age=420, private, must-revalidate']]] : [['headers', []]], $this->events());
        $this->native();
    }

    public static function provideIds(): array
    {
        return [[false, null], ['', null], ['0', null], ['raw'."\xff", 'raw'."\xff"], [42, '42']];
    }

    #[DataProvider('provideIds')]
    public function testGeneratedIdentifierTruthinessAndCoercion(mixed $value, ?string $expected)
    {
        $this->target('id');
        $GLOBALS['core_handler_boundary']['generated'] = $value;
        foreach ([new CoreBoundaryHandler(), new MigratingSessionHandler(new CoreBoundaryHandler(), new CoreBoundaryHandler()), new MarshallingSessionHandler(new CoreBoundaryHandler(), new IdentityMarshaller())] as $handler) {
            $this->target('id');
            try {
                self::assertSame($expected, $handler->create_sid());
                self::assertNotNull($expected);
            } catch (RuntimeException $error) {
                self::assertNull($expected);
                self::assertSame('Unable to create a session ID.', $error->getMessage());
            }
            $this->native();
        }
    }

    public static function provideReads(): array
    {
        return [['payload', true], ['', false], [false, true], ['0', true]];
    }

    #[DataProvider('provideReads')]
    public function testValidationPrefetchesExactlyOneRead(string|false $data, bool $valid)
    {
        $handler = new CoreBoundaryHandler();
        $handler->value = $data;
        $this->target('validate');
        self::assertSame($valid, $handler->validateId('private-id'));
        $this->native();
        self::assertSame($data, $handler->read('private-id'));
        self::assertSame([['read', ['private-id']]], $this->events());
        $this->target('read');
        self::assertSame($data, $handler->read('private-id'));
        $this->native();
    }

    public function testDeferredExceptionKeepsItsIdentityAndIsConsumed()
    {
        $handler = new CoreBoundaryHandler();
        $handler->failure = new RuntimeException('Read failed.');
        self::assertTrue($handler->validateId('private-id'));
        try {
            $handler->read('private-id');
            self::fail('Expected deferred error.');
        } catch (RuntimeException $error) {
            self::assertSame($handler->failure, $error);
        }
        $handler->failure = null;
        self::assertSame('payload', $handler->read('private-id'));
        self::assertSame([['read', ['private-id']], ['read', ['private-id']]], $this->events());
    }

    public static function provideMismatches(): array
    {
        return [['payload', 'replacement', 2], [false, 'replacement', 2], ['', '', 1]];
    }

    #[DataProvider('provideMismatches')]
    public function testOnlyEmptyPrefetchCanBeReusedForAnotherIdentifier(string|false $old, string $expected, int $reads)
    {
        $handler = new CoreBoundaryHandler();
        $handler->value = $old;
        $handler->validateId('old');
        $handler->value = 'replacement';
        self::assertSame($expected, $handler->read('new'));
        self::assertCount($reads, $this->events());
    }

    public function testMissingSessionSkipsDeletionUntilWritten()
    {
        $handler = new CoreBoundaryHandler();
        $handler->value = '';
        self::assertSame('', $handler->read('new'));
        self::assertTrue($handler->destroy('new'));
        self::assertTrue($handler->write('new', 'payload'));
        $this->target('destroy');
        self::assertTrue($handler->destroy('new'));
        $this->native();
        self::assertSame(['read', 'headers', 'write', 'headers', 'destroy'], array_column($this->events(), 0));
    }

    public static function provideWrites(): array
    {
        return [['write', '', 'destroy'], ['write', '0', 'write'], ['updateTimestamp', '', 'destroy'], ['updateTimestamp', 'payload', null]];
    }

    #[DataProvider('provideWrites')]
    public function testEmptyWritesDestroyAndTimestampUpdatesPreserveNonemptyData(string $method, string $data, ?string $event)
    {
        $handler = new CoreBoundaryHandler();
        $handler->writeResult = $handler->destroyResult = false;
        $this->target('write');
        self::assertSame(null === $event, $handler->$method('private-id', $data));
        self::assertSame(null === $event ? [] : [$event], array_column($this->events(), 0));
        if (null !== $event) {
            $this->native();
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCookieInvalidationDropsLifetimeAndPrecedesDeletion()
    {
        $handler = new CoreBoundaryHandler();
        ini_set('session.use_cookies', '1');
        $handler->open('', 'CORE');
        $handler->read('private-id');
        $GLOBALS['core_handler_boundary']['events'] = [];
        $this->target('destroy');
        self::assertTrue($handler->destroy('private-id'));
        self::assertSame([['headers', []], ['params', []], ['cookie', ['CORE', '', ['path' => '/native', 'domain' => '', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']]], ['destroy', ['private-id']]], $this->events());
        $this->native();
    }

    public function testReadingBeforeOpenKeepsTheOriginalCookieError()
    {
        ini_set('session.use_cookies', '1');
        $handler = new CoreBoundaryHandler();
        $handler->read('private-id');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Session name cannot be empty, did you forget to call "parent::open()" in "CoreBoundaryHandler"?.');
        $handler->destroy('private-id');
    }

    public function testStrictHandlerAlwaysDeletesOnceEvenForMissingSessions()
    {
        $inner = new CoreBoundaryPlainHandler();
        $handler = new StrictSessionHandler($inner);
        $handler->read('new');
        $this->target('strict_destroy');
        self::assertFalse($handler->destroy('new'));
        $this->native();
        self::assertSame(['plain-read', 'headers', 'plain-destroy'], array_column($this->events(), 0));
        self::assertFalse($handler->destroy('another'));
        self::assertSame(2, $inner->destroyed);
    }

    public function testStrictConstructorKeepsThePromotedHandlerOnFailure()
    {
        $handler = new StrictSessionHandler(new CoreBoundaryPlainHandler());
        $inner = new CoreBoundaryHandler();
        $this->target('strict_construct');
        try {
            $handler->__construct($inner);
            self::fail('Expected wrapping error.');
        } catch (LogicException $error) {
            self::assertStringContainsString('already an instance', $error->getMessage());
        }
        self::assertSame($inner, (new ReflectionProperty(StrictSessionHandler::class, 'handler'))->getValue($handler));
        $this->native();
    }

    public static function provideOperations(): array
    {
        return [['close', []], ['destroy', ['id']], ['gc', [23]], ['open', ['/unused', 'CORE']], ['write', ['id', 'payload']], ['updateTimestamp', ['id', 'payload']]];
    }

    #[DataProvider('provideOperations')]
    public function testMigrationCallsBothHandlersInOrderAndKeepsCurrentResult(string $method, array $arguments)
    {
        $current = new CoreBoundaryMigratingHandler('current', false);
        $new = new CoreBoundaryMigratingHandler('new', true);
        $handler = new MigratingSessionHandler($current, $new);
        $this->target('migrate');
        self::assertFalse($handler->$method(...$arguments));
        self::assertSame([['current-'.$method, $arguments], ['new-'.$method, $arguments]], $this->events());
        $this->native();
    }

    public function testMigrationDoesNotSuppressNewHandlerExceptions()
    {
        $handler = new MigratingSessionHandler(new CoreBoundaryMigratingHandler('current', true), new CoreBoundaryMigratingHandler('new', false));
        $GLOBALS['core_handler_boundary']['hooks']['new-write'] = static function () { throw new RuntimeException('New write failed.'); };
        try {
            $handler->write('id', 'payload');
            self::fail('Expected new handler failure.');
        } catch (RuntimeException $error) {
            self::assertSame('New write failed.', $error->getMessage());
        }
        self::assertSame(['current-write', 'new-write'], array_column($this->events(), 0));
    }

    public function testMigrationWrapsPlainHandlersAndReadsOnlyCurrentStorage()
    {
        $handler = new MigratingSessionHandler(new CoreBoundaryPlainHandler(), new CoreBoundaryPlainHandler());
        self::assertInstanceOf(StrictSessionHandler::class, (new ReflectionProperty(MigratingSessionHandler::class, 'currentHandler'))->getValue($handler));
        self::assertInstanceOf(StrictSessionHandler::class, (new ReflectionProperty(MigratingSessionHandler::class, 'writeOnlyHandler'))->getValue($handler));
        self::assertSame('', $handler->read('id'));
        self::assertSame([['plain-read', ['id']]], $this->events());
    }

    public function testClearKeepsCurrentBeforeOptionalNewHandler()
    {
        $handler = new MigratingSessionHandler(new CoreBoundaryClearable(), new CoreBoundaryClearable());
        $this->target('clear');
        $handler->clear();
        self::assertSame([['clear', []], ['clear', []]], $this->events());
        $this->native();
        $handler = new MigratingSessionHandler(new CoreBoundaryHandler(), new CoreBoundaryClearable());
        $this->expectException(LogicException::class);
        $handler->clear();
    }

    public static function provideClearWrappers(): array
    {
        return [['strict'], ['marshalling']];
    }

    #[DataProvider('provideClearWrappers')]
    public function testClearWrappersPreserveUnsupportedHandlerErrors(string $kind)
    {
        $handler = 'strict' === $kind ? new StrictSessionHandler(new CoreBoundaryPlainHandler()) : new MarshallingSessionHandler(new CoreBoundaryHandler(), new IdentityMarshaller());
        $this->target('clear');
        try {
            $handler->clear();
            self::fail('Expected unsupported clearing.');
        } catch (LogicException $error) {
            self::assertStringContainsString('does not support clearing all sessions.', $error->getMessage());
        }
        $this->native();
    }

    public static function provideMarshallReads(): array
    {
        return [[false, null, false], ['payload', null, 'decoded:payload'], ['', null, 'decoded:'], ['payload', 'domain', ''], ['payload', 'runtime', null]];
    }

    #[DataProvider('provideMarshallReads')]
    public function testMarshallingReadOnlyConvertsDomainErrors(string|false $value, ?string $error, string|false|null $expected)
    {
        $inner = new CoreBoundaryHandler();
        $inner->value = $value;
        $codec = new CoreBoundaryMarshaller();
        $codec->error = $error;
        $handler = new MarshallingSessionHandler($inner, $codec);
        $this->target('decode');
        try {
            self::assertSame($expected, $handler->read('id'));
            self::assertNotSame('runtime', $error);
        } catch (RuntimeException $failure) {
            self::assertSame('runtime', $error);
            self::assertSame('Decode failed.', $failure->getMessage());
        }
        self::assertSame(false === $value ? ['read'] : ['read', 'decode'], array_column($this->events(), 0));
        $this->native();
    }

    public static function provideMarshalWrites(): array
    {
        return [['', [], true, ['destroy']], ['payload', [], true, ['encode', 'write']], ['payload', ['data' => false], false, ['encode']], ['payload', ['data' => null], true, ['encode', 'write']]];
    }

    #[DataProvider('provideMarshalWrites')]
    public function testMarshallingWriteKeepsEmptyDeletionAndIssetFailureSemantics(string $data, array $failed, bool $result, array $events)
    {
        $codec = new CoreBoundaryMarshaller();
        $codec->failed = $failed;
        $handler = new MarshallingSessionHandler(new CoreBoundaryHandler(), $codec);
        $this->target('encode');
        self::assertSame($result, $handler->write('id', $data));
        self::assertSame($events, array_column($this->events(), 0));
        $this->native();
    }

    public function testIdentityMarshallerPreservesKeysReferencesAndFailedOutput()
    {
        $data = 'one';
        $values = [7 => &$data, "raw\xff" => 'two'];
        $failed = ['unchanged'];
        $result = (new IdentityMarshaller())->marshall($values, $failed);
        self::assertSame($values, $result);
        $result[7] = 'changed';
        self::assertSame('changed', $data);
        self::assertSame(['unchanged'], $failed);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('IdentityMarshaller::marshall accepts only string as data.');
        (new IdentityMarshaller())->marshall(['ok', new stdClass()], $failed);
    }

    private function target(string $name): void
    {
        $GLOBALS['core_handler_boundary']['target'] = 'symfony_rust_core_handler_'.$name;
        $GLOBALS['core_handler_boundary']['observed'] = false;
        $GLOBALS['core_handler_boundary']['sensitive'] = false;
        unset($GLOBALS['core_handler_boundary']['sensitive']);
    }

    private function native(): void
    {
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['core_handler_boundary']['observed']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['core_handler_boundary']['sensitive'] ?? false);
    }

    private function events(): array
    {
        return $GLOBALS['core_handler_boundary']['events'];
    }
}

class CoreBoundaryHandler extends AbstractSessionHandler
{
    public string|false $value = 'payload';
    public ?Throwable $failure = null;
    public bool $writeResult = true;
    public bool $destroyResult = true;

    public function close(): bool
    {
        return true;
    }

    public function gc(int $maxlifetime): int|false
    {
        return 0;
    }

    protected function doRead(string $sessionId): string|false
    {
        core_handler_event('read', $sessionId);
        if ($this->failure) {
            throw $this->failure;
        }

        return $this->value;
    }

    protected function doWrite(string $sessionId, string $data): bool
    {
        core_handler_event('write', $sessionId, $data);

        return $this->writeResult;
    }

    protected function doDestroy(string $sessionId): bool
    {
        core_handler_event('destroy', $sessionId);

        return $this->destroyResult;
    }
}

class CoreBoundaryClearable extends CoreBoundaryHandler implements ClearableSessionHandlerInterface
{
    public function clear(): void
    {
        core_handler_event('clear');
    }
}

class CoreBoundaryPlainHandler implements SessionHandlerInterface
{
    public int $destroyed = 0;

    public function open(string $savePath, string $sessionName): bool
    {
        core_handler_event('plain-open', $savePath, $sessionName);

        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function gc(int $maxlifetime): int|false
    {
        return 0;
    }

    public function read(string $sessionId): string|false
    {
        core_handler_event('plain-read', $sessionId);

        return '';
    }

    public function write(string $sessionId, string $data): bool
    {
        return true;
    }

    public function destroy(string $sessionId): bool
    {
        ++$this->destroyed;
        core_handler_event('plain-destroy', $sessionId);

        return false;
    }
}

class CoreBoundaryMigratingHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(private string $name, private bool $result)
    {
    }

    public function open(string $savePath, string $sessionName): bool
    {
        core_handler_event($this->name.'-open', $savePath, $sessionName);

        return $this->result;
    }

    public function close(): bool
    {
        core_handler_event($this->name.'-close');

        return $this->result;
    }

    public function gc(int $maxlifetime): int|false
    {
        core_handler_event($this->name.'-gc', $maxlifetime);

        return $this->result ? 3 : false;
    }

    public function read(string $sessionId): string|false
    {
        core_handler_event($this->name.'-read', $sessionId);

        return '';
    }

    public function write(string $sessionId, string $data): bool
    {
        core_handler_event($this->name.'-write', $sessionId, $data);

        return $this->result;
    }

    public function destroy(string $sessionId): bool
    {
        core_handler_event($this->name.'-destroy', $sessionId);

        return $this->result;
    }

    public function validateId(string $sessionId): bool
    {
        return true;
    }

    public function updateTimestamp(string $sessionId, string $data): bool
    {
        core_handler_event($this->name.'-updateTimestamp', $sessionId, $data);

        return $this->result;
    }
}

class CoreBoundaryMarshaller implements MarshallerInterface
{
    public ?string $error = null;
    public array $failed = [];

    public function marshall(array $values, ?array &$failed): array
    {
        core_handler_event('encode', $values);
        $failed = $this->failed;

        return ['data' => 'encoded:'.$values['data']];
    }

    public function unmarshall(string $value): mixed
    {
        core_handler_event('decode', $value);
        if ('domain' === $this->error) {
            throw new DomainException('Decode failed.');
        }
        if ('runtime' === $this->error) {
            throw new RuntimeException('Decode failed.');
        }

        return 'decoded:'.$value;
    }
}
