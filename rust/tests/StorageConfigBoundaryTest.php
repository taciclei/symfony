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
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

use function Symfony\Component\HttpFoundation\Session\Storage\storage_config_record;

require_once __DIR__.'/Fixtures/StorageConfigFunctions.php';

final class StorageConfigBoundaryTest extends TestCase
{
    private bool $shutdown;

    protected function setUp(): void
    {
        $property = new ReflectionProperty(NativeSessionStorage::class, 'shutdownRegistered');
        $this->shutdown = $property->getValue();
        $property->setValue(null, false);
        $GLOBALS['storage_config_boundary'] = ['calls' => [], 'hooks' => [], 'native' => false, 'headers' => false, 'status' => \PHP_SESSION_NONE];
        $GLOBALS['native_session_boundary'] = ['calls' => [], 'hooks' => [], 'native' => false];
        foreach (['headers', 'status', 'ini'] as $name) {
            $GLOBALS['native_session_boundary']['hooks'][$name] = static fn (...$args) => storage_config_record($name, $args);
        }
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(NativeSessionStorage::class, 'shutdownRegistered'))->setValue(null, $this->shutdown);
        unset($GLOBALS['storage_config_boundary'], $GLOBALS['native_session_boundary']);
    }

    public function testConstructionPreservesDefaultsInputReferencesAndVirtualOrder()
    {
        $value = null;
        $options = ['custom' => true, 'cache_expire' => &$value, 'use_cookies' => 0];
        $handler = new StorageConfigHandler();
        $metadata = new MetadataBag();
        new StorageConfigConstruction($options, $handler, $metadata);
        $calls = $GLOBALS['storage_config_boundary']['calls'];
        self::assertSame(['shutdown', 'metadata', 'options', 'handler'], array_column($calls, 0));
        self::assertSame([$metadata], $calls[1][1]);
        self::assertSame([$handler], $calls[3][1]);
        self::assertSame(['custom' => true, 'cache_expire' => null, 'use_cookies' => 0, 'cache_limiter' => '', 'lazy_write' => 1, 'use_strict_mode' => 1], $calls[2][1][0]);
        $value = 19;
        self::assertSame(19, $calls[2][1][0]['cache_expire']);
        self::assertSame(['custom', 'cache_expire', 'use_cookies'], array_keys($options));
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_config_boundary']['native']);
    }

    public function testShutdownRegistrationIsSharedAcrossInstances()
    {
        new StorageConfigConstruction();
        new StorageConfigConstruction();
        self::assertSame(['shutdown', 'metadata', 'options', 'handler', 'metadata', 'options', 'handler'], array_column($GLOBALS['storage_config_boundary']['calls'], 0));
        self::assertSame(['cache_limiter' => '', 'cache_expire' => 0, 'use_cookies' => 1, 'lazy_write' => 1, 'use_strict_mode' => 1], $GLOBALS['storage_config_boundary']['calls'][2][1][0]);
        self::assertTrue((new ReflectionProperty(NativeSessionStorage::class, 'shutdownRegistered'))->getValue());
    }

    public static function provideConstructionFailures(): array
    {
        return [['shutdown', ['shutdown'], false], ['metadata', ['shutdown', 'metadata'], true], ['options', ['shutdown', 'metadata', 'options'], true], ['handler', ['shutdown', 'metadata', 'options', 'handler'], true]];
    }

    #[DataProvider('provideConstructionFailures')]
    public function testConstructionRetainsPartialState(string $operation, array $calls, bool $registered)
    {
        $GLOBALS['storage_config_boundary']['hooks'][$operation] = static function () { throw new RuntimeException('Construction failed.'); };
        try {
            new StorageConfigConstruction();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Construction failed.', $error->getMessage());
        }
        self::assertSame($calls, array_column($GLOBALS['storage_config_boundary']['calls'], 0));
        self::assertSame($registered, (new ReflectionProperty(NativeSessionStorage::class, 'shutdownRegistered'))->getValue());
    }

    public function testShutdownRegistrationCanReenterConstruction()
    {
        $GLOBALS['storage_config_boundary']['hooks']['shutdown'] = static function () {
            unset($GLOBALS['storage_config_boundary']['hooks']['shutdown']);
            new StorageConfigConstruction(['nested' => true]);
        };
        new StorageConfigConstruction(['outer' => true]);
        self::assertSame(['shutdown', 'shutdown', 'metadata', 'options', 'handler', 'metadata', 'options', 'handler'], array_column($GLOBALS['storage_config_boundary']['calls'], 0));
        self::assertTrue($GLOBALS['storage_config_boundary']['calls'][3][1][0]['nested']);
        self::assertTrue($GLOBALS['storage_config_boundary']['calls'][6][1][0]['outer']);
    }

    public static function provideGuards(): array
    {
        return [[true, \PHP_SESSION_NONE, ['headers']], ['0', \PHP_SESSION_ACTIVE, ['headers', 'status']], [false, '2', ['headers', 'status', 'flip', 'ini']], [false, 2.0, ['headers', 'status', 'flip', 'ini']], [false, null, ['headers', 'status', 'flip', 'ini']], [[], \PHP_SESSION_NONE, ['headers', 'status', 'flip', 'ini']]];
    }

    #[DataProvider('provideGuards')]
    public function testOptionsKeepHeaderTruthinessAndStrictSessionStatus(mixed $headers, mixed $status, array $calls)
    {
        $GLOBALS['storage_config_boundary']['headers'] = $headers;
        $GLOBALS['storage_config_boundary']['status'] = $status;
        (new StorageConfigStorage())->setOptions(['name' => 'SID']);
        self::assertSame($calls, array_column($GLOBALS['storage_config_boundary']['calls'], 0));
        self::assertSame([0], $GLOBALS['storage_config_boundary']['calls'][0][1]);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_config_boundary']['native']);
    }

    public function testAllAllowedOptionsAreWrittenInInputOrder()
    {
        $names = ['cache_expire', 'cache_limiter', 'cookie_domain', 'cookie_httponly', 'cookie_lifetime', 'cookie_path', 'cookie_secure', 'cookie_samesite', 'gc_divisor', 'gc_maxlifetime', 'gc_probability', 'lazy_write', 'name', 'serialize_handler', 'use_strict_mode', 'use_cookies'];
        $values = array_combine(array_reverse($names), range(1, count($names)));
        (new StorageConfigStorage())->setOptions($values + ['auto_start' => 1, 'session.name' => 'ignored', 'NAME' => 'ignored', 'raw'.chr(255) => 'ignored', 0 => 'ignored']);
        self::assertSame($names, $GLOBALS['storage_config_boundary']['calls'][2][1][0]);
        self::assertSame(array_map(static fn ($name, $value) => ['ini', ['session.'.$name, $value]], array_keys($values), $values), array_slice($GLOBALS['storage_config_boundary']['calls'], 3));
    }

    public static function provideSecure(): array
    {
        return [['auto', false], ['AUTO', true], ['', true], [null, true], [false, true], [0, true], [new stdClass(), true]];
    }

    #[DataProvider('provideSecure')]
    public function testOnlyTheExactSecureAutoValueIsSkipped(mixed $value, bool $written)
    {
        (new StorageConfigStorage())->setOptions(['cookie_secure' => $value]);
        self::assertSame($written ? [['ini', ['session.cookie_secure', $value]]] : [], array_slice($GLOBALS['storage_config_boundary']['calls'], 3));
    }

    public function testOptionIterationKeepsLiveLaterReferencesAndItsInputSnapshot()
    {
        $later = 'first';
        $input = ['name' => 'SID', 'cookie_path' => &$later];
        $GLOBALS['storage_config_boundary']['hooks']['ini'] = static function ($name) use (&$later, &$input) {
            if ('session.name' === $name) {
                $later = '/changed';
                $input = [];
            }
        };
        (new StorageConfigStorage())->setOptions($input);
        self::assertSame([['ini', ['session.name', 'SID']], ['ini', ['session.cookie_path', '/changed']]], array_slice($GLOBALS['storage_config_boundary']['calls'], 3));
        self::assertSame([], $input);
    }

    public function testNamespaceWhitelistUsesIssetAndKeepsIntegerAndBinaryKeys()
    {
        $GLOBALS['storage_config_boundary']['flip'] = static fn () => ['name' => null, 'extra' => false, 0 => true, "raw\xff" => 0];
        (new StorageConfigStorage())->setOptions(['name' => 'ignored', 'extra' => null, 0 => 'zero', "raw\xff" => 'bytes']);
        self::assertSame([['ini', ['session.extra', null]], ['ini', ['session.0', 'zero']], ['ini', ["session.raw\xff", 'bytes']]], array_slice($GLOBALS['storage_config_boundary']['calls'], 3));
    }

    public function testWhitelistReferencesAreReadAfterEarlierIniCallbacks()
    {
        $allowed = false;
        $GLOBALS['storage_config_boundary']['flip'] = static function () use (&$allowed) { return ['name' => true, 'cookie_path' => &$allowed]; };
        $GLOBALS['storage_config_boundary']['hooks']['ini'] = static function () use (&$allowed) { $allowed = null; };
        (new StorageConfigStorage())->setOptions(['name' => 'SID', 'cookie_path' => '/ignored']);
        self::assertSame([['ini', ['session.name', 'SID']]], array_slice($GLOBALS['storage_config_boundary']['calls'], 3));
        self::assertNull($allowed);
    }

    public function testOptionFailureStopsAfterEarlierWrites()
    {
        $GLOBALS['storage_config_boundary']['hooks']['ini'] = static function ($name) {
            if ('session.name' === $name) {
                throw new RuntimeException('INI failed.');
            }
        };
        try {
            (new StorageConfigStorage())->setOptions(['cookie_path' => '/', 'name' => 'SID', 'use_cookies' => 0]);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('INI failed.', $error->getMessage());
        }
        self::assertSame([['ini', ['session.cookie_path', '/']], ['ini', ['session.name', 'SID']]], array_slice($GLOBALS['storage_config_boundary']['calls'], 3));
    }

    public static function provideHandlers(): array
    {
        return [['interface'], ['proxy'], ['bare'], ['default']];
    }

    #[DataProvider('provideHandlers')]
    public function testHandlerWrappingAndRegistration(string $kind)
    {
        $raw = new StorageConfigHandler();
        $provided = match ($kind) {
            'interface' => $raw, 'proxy' => new SessionHandlerProxy($raw), 'bare' => new StorageConfigProxy(), 'default' => null,
        };
        $storage = new StorageConfigStorage();
        $storage->setSaveHandler($provided);
        $actual = $storage->getSaveHandler();
        if ('interface' === $kind) {
            self::assertInstanceOf(SessionHandlerProxy::class, $actual);
            self::assertSame($raw, $actual->getHandler());
        } elseif ('default' === $kind) {
            self::assertInstanceOf(SessionHandlerProxy::class, $actual);
            self::assertInstanceOf(StrictSessionHandler::class, $actual->getHandler());
            self::assertTrue($actual->getHandler()->isWrapper());
        } else {
            self::assertSame($provided, $actual);
        }
        self::assertSame('bare' === $kind ? [['headers', [0]], ['status', []]] : [['headers', [0]], ['status', []], ['register', [$actual, false]]], $GLOBALS['storage_config_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_config_boundary']['native']);
    }

    #[DataProvider('provideGuards')]
    public function testHandlerIsPublishedBeforeGuards(mixed $headers, mixed $status, array $calls)
    {
        $GLOBALS['storage_config_boundary']['headers'] = $headers;
        $GLOBALS['storage_config_boundary']['status'] = $status;
        $storage = new StorageConfigStorage();
        $raw = new StorageConfigHandler();
        $GLOBALS['storage_config_boundary']['hooks']['headers'] = static function () use ($storage, $raw, $headers) {
            self::assertSame($raw, $storage->getSaveHandler()->getHandler());

            return $headers;
        };
        $storage->setSaveHandler($raw);
        self::assertSame(array_map(static fn ($name) => 'flip' === $name ? 'register' : $name, array_values(array_filter($calls, static fn ($name) => 'ini' !== $name))), array_column($GLOBALS['storage_config_boundary']['calls'], 0));
    }

    public function testHandlerRegistrationReadsTheCurrentPropertyAfterCallbacks()
    {
        $storage = new StorageConfigStorage();
        $replacement = new SessionHandlerProxy(new StorageConfigHandler());
        $GLOBALS['storage_config_boundary']['hooks']['headers'] = static function () use ($storage, $replacement) {
            $storage->inject($replacement);

            return false;
        };
        $storage->setSaveHandler(new StorageConfigHandler());
        self::assertSame(['register', [$replacement, false]], $GLOBALS['storage_config_boundary']['calls'][2]);
        self::assertSame($replacement, $storage->getSaveHandler());
    }

    public function testHandlerCallbackCanDisableEngineRegistration()
    {
        $storage = new StorageConfigStorage();
        $replacement = new StorageConfigProxy();
        $GLOBALS['storage_config_boundary']['hooks']['headers'] = static function () use ($storage, $replacement) {
            $storage->inject($replacement);

            return false;
        };
        $storage->setSaveHandler(new StorageConfigHandler());
        self::assertSame([['headers', [0]], ['status', []]], $GLOBALS['storage_config_boundary']['calls']);
        self::assertSame($replacement, $storage->getSaveHandler());
    }

    public function testRegistrationFailureKeepsThePublishedHandler()
    {
        $GLOBALS['storage_config_boundary']['hooks']['register'] = static function () { throw new RuntimeException('Registration failed.'); };
        $storage = new StorageConfigStorage();
        $raw = new StorageConfigHandler();
        try {
            $storage->setSaveHandler($raw);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Registration failed.', $error->getMessage());
        }
        self::assertSame($raw, $storage->getSaveHandler()->getHandler());
    }

    public function testNativeCallbacksRemainSensitive()
    {
        new StorageConfigConstruction();
        $storage = new StorageConfigStorage();
        $storage->setOptions(['name' => 'SID']);
        $storage->setSaveHandler(null);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_config_boundary']['native']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_config_boundary']['sensitive'] ?? false);
    }
}

class StorageConfigConstruction extends NativeSessionStorage
{
    public function setMetadataBag(?MetadataBag $metaBag): void
    {
        storage_config_record('metadata', [$metaBag]);
    }

    public function setOptions(array $options): void
    {
        storage_config_record('options', [$options]);
    }

    public function setSaveHandler(AbstractProxy|SessionHandlerInterface|null $saveHandler): void
    {
        storage_config_record('handler', [$saveHandler]);
    }
}
class StorageConfigStorage extends NativeSessionStorage
{
    public function __construct()
    {
    }

    public function inject(AbstractProxy|SessionHandlerInterface $handler): void
    {
        $this->saveHandler = $handler;
    }
}
class StorageConfigProxy extends AbstractProxy
{
}
class StorageConfigHandler implements SessionHandlerInterface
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

    public function gc(int $maxlifetime): int|false
    {
        return 0;
    }
}
