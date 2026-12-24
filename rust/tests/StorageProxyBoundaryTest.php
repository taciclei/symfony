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
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

use function Symfony\Component\HttpFoundation\Session\Storage\Proxy\storage_proxy_record;

require_once __DIR__.'/Fixtures/StorageProxyFunctions.php';

final class StorageProxyBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['storage_proxy_boundary'] = ['calls' => [], 'hooks' => [], 'native' => false, 'status' => \PHP_SESSION_NONE, 'create' => 'generated', 'active' => false, 'id' => 'SID', 'name' => 'SESSION'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['storage_proxy_boundary']);
    }

    public static function provideStatuses(): array
    {
        return [[\PHP_SESSION_ACTIVE, true], [\PHP_SESSION_NONE, false], ['2', false], [2.0, false], [true, false], [null, false], [[], false], [new stdClass(), false]];
    }

    #[DataProvider('provideStatuses')]
    public function testActivityRequiresTheExactPhpSessionStatus(mixed $status, bool $expected)
    {
        $GLOBALS['storage_proxy_boundary']['status'] = $status;
        self::assertSame($expected, (new class extends AbstractProxy {})->isActive());
        self::assertSame([['status', []]], $GLOBALS['storage_proxy_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
    }

    public static function provideSetters(): array
    {
        return [['setId', 'id', 'ID'], ['setName', 'name', 'name']];
    }

    #[DataProvider('provideSetters')]
    public function testMutationUsesVirtualActivityAndForwardsOneArgument(string $method, string $function, string $label)
    {
        $proxy = new StorageProxyMutable();
        $proxy->$method("raw\xff");
        self::assertSame([['active', []], [$function, ["raw\xff"]]], $GLOBALS['storage_proxy_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
        $GLOBALS['storage_proxy_boundary']['calls'] = [];
        $GLOBALS['storage_proxy_boundary']['active'] = true;
        try {
            $proxy->$method('blocked');
            self::fail('Expected failure.');
        } catch (LogicException $error) {
            self::assertSame('Cannot change the '.$label.' of an active session.', $error->getMessage());
        }
        self::assertSame([['active', []]], $GLOBALS['storage_proxy_boundary']['calls']);
    }

    public function testActivityFailurePreventsTheEngineMutation()
    {
        $GLOBALS['storage_proxy_boundary']['hooks']['active'] = static function () { throw new RuntimeException('Activity failed.'); };
        try {
            (new StorageProxyMutable())->setId('SID');
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Activity failed.', $error->getMessage());
        }
        self::assertSame([['active', []]], $GLOBALS['storage_proxy_boundary']['calls']);
    }

    public static function provideHandlers(): array
    {
        return [['native', true, true], ['user', false, false], ['strict-native', false, true], ['strict-user', false, false]];
    }

    #[DataProvider('provideHandlers')]
    public function testConstructionDistinguishesInternalAndStrictWrappers(string $kind, bool $wrapper, bool $engine)
    {
        $handler = match ($kind) {
            'native' => new SessionHandler(), 'user' => new StorageProxyHandler(), 'strict-native' => new StrictSessionHandler(new SessionHandler()), 'strict-user' => new StrictSessionHandler(new StorageProxyHandler()),
        };
        $proxy = new SessionHandlerProxy($handler);
        self::assertSame($handler, $proxy->getHandler());
        self::assertSame($wrapper, $proxy->isWrapper());
        self::assertSame($engine ? ini_get('session.save_handler') : 'user', $proxy->getSaveHandlerName());
    }

    public function testConstructionPublishesWrapperBeforeTheStrictHookAndDoesNotRecheckIt()
    {
        $proxy = new StorageProxyMutableHandler(new StorageProxyHandler());
        $strict = new StorageProxyStrict(new StorageProxyHandler());
        $GLOBALS['storage_proxy_boundary']['hooks']['wrapper'] = static function () use ($proxy, $strict) {
            self::assertSame($strict, $proxy->getHandler());
            self::assertFalse($proxy->isWrapper());
            $proxy->flags(true, 'changed');

            return false;
        };
        $proxy->__construct($strict);
        self::assertTrue($proxy->isWrapper());
        self::assertSame('user', $proxy->getSaveHandlerName());
        self::assertSame([['wrapper', []]], $GLOBALS['storage_proxy_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
    }

    public function testStrictFailureLeavesPromotedHandlerAndWrapperAssigned()
    {
        $proxy = new StorageProxyMutableHandler(new SessionHandler());
        $proxy->flags(true, 'old');
        $strict = new StorageProxyStrict(new StorageProxyHandler());
        $GLOBALS['storage_proxy_boundary']['hooks']['wrapper'] = static function () { throw new RuntimeException('Wrapper failed.'); };
        try {
            $proxy->__construct($strict);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Wrapper failed.', $error->getMessage());
        }
        self::assertSame($strict, $proxy->getHandler());
        self::assertFalse($proxy->isWrapper());
        self::assertSame('old', $proxy->getSaveHandlerName());
    }

    public static function provideIds(): array
    {
        return [[null, null], [false, null], ['', null], ['0', null], [0, null], [[], null], ['raw'."\xff", 'raw'."\xff"], [42, '42'], [true, '1']];
    }

    #[DataProvider('provideIds')]
    public function testIdentifierGenerationPreservesTruthinessAndReturnCoercion(mixed $value, ?string $expected)
    {
        $proxy = new SessionHandlerProxy(new StorageProxyHandler());
        $GLOBALS['storage_proxy_boundary']['create'] = $value;
        if (null === $expected) {
            try {
                $proxy->create_sid();
                self::fail('Expected failure.');
            } catch (RuntimeException $error) {
                self::assertSame('Unable to create a session ID.', $error->getMessage());
            }
        } else {
            self::assertSame($expected, $proxy->create_sid());
        }
        self::assertSame([['create', []]], $GLOBALS['storage_proxy_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
    }

    public function testValidationDefaultsToTrueForOrdinaryHandlers()
    {
        $proxy = new SessionHandlerProxy(new StorageProxyHandler());
        self::assertTrue($proxy->validateId('private-id'));
        self::assertSame([], $GLOBALS['storage_proxy_boundary']['calls']);
    }

    public static function provideBooleans(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('provideBooleans')]
    public function testTimestampHandlersReceiveTheirOwnCalls(bool $result)
    {
        $handler = new StorageProxyTimestampHandler();
        $proxy = new SessionHandlerProxy($handler);
        $GLOBALS['storage_proxy_boundary']['validate'] = $GLOBALS['storage_proxy_boundary']['update'] = $result;
        self::assertSame($result, $proxy->validateId('private-id'));
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
        $GLOBALS['storage_proxy_boundary']['native'] = false;
        self::assertSame($result, $proxy->updateTimestamp('private-id', 'data'));
        self::assertSame([['validate', ['private-id']], ['update', ['private-id', 'data']]], $GLOBALS['storage_proxy_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
    }

    public function testUpdateFallbackUsesTheVirtualWriteMethod()
    {
        $proxy = new StorageProxyMutableHandler(new StorageProxyHandler());
        $GLOBALS['storage_proxy_boundary']['virtual_write'] = false;
        self::assertFalse($proxy->updateTimestamp('private-id', 'data'));
        self::assertSame([['virtual_write', ['private-id', 'data']]], $GLOBALS['storage_proxy_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['native']);
    }

    public static function provideMagicResults(): array
    {
        return [['0', false], ['', false], [[], false], [[1], true], [new stdClass(), true]];
    }

    #[DataProvider('provideMagicResults')]
    public function testValidationReadsTheCurrentHandlerAndAppliesLogicalBooleanConversion(mixed $value, bool $expected)
    {
        $proxy = new StorageProxyMagicHandler();
        $proxy->sequence = [new StorageProxyTimestampHandler(), new StorageProxyHandler()];
        $GLOBALS['storage_proxy_boundary']['raw_validate'] = $value;
        self::assertSame($expected, $proxy->validateId('private-id'));
        self::assertSame([['handler_read', []], ['handler_read', []], ['raw_validate', ['private-id']]], $GLOBALS['storage_proxy_boundary']['calls']);
    }

    public function testTimestampReturnContractIsAppliedAfterTheCurrentHandlerCall()
    {
        $proxy = new StorageProxyMagicHandler();
        $proxy->sequence = [new StorageProxyTimestampHandler(), new StorageProxyHandler()];
        $GLOBALS['storage_proxy_boundary']['raw_update'] = [];
        try {
            $proxy->updateTimestamp('private-id', 'data');
            self::fail('Expected failure.');
        } catch (TypeError $error) {
            self::assertSame(SessionHandlerProxy::class.'::updateTimestamp(): Return value must be of type bool, array returned', $error->getMessage());
        }
        self::assertSame([['handler_read', []], ['handler_read', []], ['raw_update', ['private-id', 'data']]], $GLOBALS['storage_proxy_boundary']['calls']);
    }

    public function testNativeFramesAreSensitiveAndPublicAttributesAreUnchanged()
    {
        (new StorageProxyMutable())->setName('SID');
        $proxy = new SessionHandlerProxy(new StorageProxyStrict(new StorageProxyHandler()));
        $proxy->create_sid();
        $proxy->validateId('private-id');
        $proxy->updateTimestamp('private-id', 'data');
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_proxy_boundary']['sensitive'] ?? false);
        foreach (['read', 'write', 'destroy', 'validateId', 'updateTimestamp'] as $method) {
            self::assertSame([SensitiveParameter::class], array_map(static fn ($attribute) => $attribute->getName(), (new ReflectionMethod(SessionHandlerProxy::class, $method))->getParameters()[0]->getAttributes()));
        }
    }
}

class StorageProxyMutable extends AbstractProxy
{
    public function isActive(): bool
    {
        return storage_proxy_record('active');
    }
}
class StorageProxyMutableHandler extends SessionHandlerProxy
{
    public function flags(bool $wrapper, ?string $name): void
    {
        $this->wrapper = $wrapper;
        $this->saveHandlerName = $name;
    }

    public function write(#[SensitiveParameter] string $id, string $data): bool
    {
        return storage_proxy_record('virtual_write', [$id, $data]);
    }
}
class StorageProxyMagicHandler extends SessionHandlerProxy
{
    public array $sequence = [];

    public function __construct()
    {
        unset($this->handler);
    }

    public function __get(string $name): mixed
    {
        storage_proxy_record('handler_read');

        return array_shift($this->sequence);
    }
}
class StorageProxyStrict extends StrictSessionHandler
{
    public function isWrapper(): bool
    {
        return (bool) storage_proxy_record('wrapper');
    }
}
class StorageProxyHandler implements SessionHandlerInterface
{
    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        return '';
    }

    public function write(string $id, string $data): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        return true;
    }

    public function gc(int $lifetime): int|false
    {
        return 0;
    }

    public function validateId(string $id): mixed
    {
        return storage_proxy_record('raw_validate', [$id]);
    }

    public function updateTimestamp(string $id, string $data): mixed
    {
        return storage_proxy_record('raw_update', [$id, $data]);
    }
}
class StorageProxyTimestampHandler extends StorageProxyHandler implements SessionUpdateTimestampHandlerInterface
{
    public function validateId(string $id): bool
    {
        return storage_proxy_record('validate', [$id]);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return storage_proxy_record('update', [$id, $data]);
    }
}
