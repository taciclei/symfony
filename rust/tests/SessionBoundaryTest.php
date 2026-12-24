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
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

final class SessionBoundaryTest extends TestCase
{
    public function testConstructorPublishesBagsInOrderThroughVirtualRegistration()
    {
        $session = new SessionBoundarySession(new SessionBoundaryStorage());
        self::assertSame([
            ['attributes', AttributeBag::class, false, true, extension_loaded('symfony_rust')],
            ['flashes', FlashBag::class, true, true, extension_loaded('symfony_rust')],
        ], $session->registrations);
        self::assertSame(0, $session->getUsageIndex());
        $default = new SessionBoundarySession();
        self::assertInstanceOf(NativeSessionStorage::class, (new ReflectionProperty(Session::class, 'storage'))->getValue($default));
    }

    public function testConstructorKeepsSuppliedBagsAndMagicReporter()
    {
        $reporter = new class {
            public array $calls = [];

            public function __call(string $name, array $arguments): void
            {
                $this->calls[] = [$name, $arguments];
            }
        };
        $attributes = new AttributeBag('custom_attributes');
        $attributes->setName('custom');
        $flashes = new FlashBag('custom_flashes');
        $flashes->setName('messages');
        $storage = new SessionBoundaryStorage();
        $session = new Session($storage, $attributes, $flashes, [$reporter, 'report']);
        self::assertSame($attributes, (new ReflectionProperty(Session::class, 'attributeBag'))->getValue($session));
        self::assertSame('custom', (new ReflectionProperty(Session::class, 'attributeName'))->getValue($session));
        self::assertSame('messages', (new ReflectionProperty(Session::class, 'flashName'))->getValue($session));
        self::assertSame($storage->metadata, $session->getMetadataBag());
        self::assertSame([['report', []]], $reporter->calls);
    }

    public static function provideTouches(): array
    {
        $cases = [];
        foreach (['isEmpty', 'getMetadataBag'] as $method) {
            foreach ([-2, -1, 0, \PHP_INT_MAX - 1] as $index) {
                $cases[] = [$method, $index];
            }
        }

        return $cases;
    }

    #[DataProvider('provideTouches')]
    public function testUsageUsesTheLiveReferenceAndZeroArgumentReporter(string $method, int $index)
    {
        $calls = [];
        $storage = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($storage, null, null, static function () use (&$calls, &$session) {
            $calls[] = [$session->getUsageIndex(), func_num_args(), SessionBoundarySession::nativeFrame()];
        });
        $session->started = true;
        $usage = &$session->getUsageIndex();
        $usage = $index;
        $result = $session->$method();
        self::assertSame($index + 1, $usage);
        self::assertSame($index >= -1 ? [[$index + 1, 0, extension_loaded('symfony_rust')]] : [], $calls);
        self::assertSame('isEmpty' === $method ? true : $storage->metadata, $result);
    }

    public static function provideData(): array
    {
        return [[[], true], [[null, false, 0, '0', '', []], true], [[[], ['value' => null]], false], [[false, 'value', []], false], [[new stdClass()], false]];
    }

    #[DataProvider('provideData')]
    public function testEmptyUsesPhpTruthinessWithoutStartingTheSession(array $data, bool $empty)
    {
        $session = new SessionBoundarySession(new SessionBoundaryStorage(), null, null, static function () { throw new LogicException('Must not report.'); });
        (new ReflectionProperty(Session::class, 'data'))->setValue($session, $data);
        self::assertSame($empty, $session->isEmpty());
        self::assertSame(0, $session->getUsageIndex());
        self::assertSame([extension_loaded('symfony_rust')], $session->startedFrames);
        self::assertSame($data, (new ReflectionProperty(Session::class, 'data'))->getValue($session));
    }

    public function testEmptyAcquiresDataAfterTheReporterAndSharesBagReferences()
    {
        $session = new SessionBoundarySession(new SessionBoundaryStorage(), null, null, static function () use (&$session) {
            (new ReflectionProperty(Session::class, 'data'))->setValue($session, ['late' => [true]]);
        });
        $session->started = true;
        Closure::bind(function () { unset($this->data); }, $session, Session::class)();
        self::assertFalse($session->isEmpty());
        self::assertSame(1, $session->getUsageIndex());
        $actual = new Session(new MockArraySessionStorage());
        self::assertTrue($actual->isEmpty());
        $actual->set('value', true);
        self::assertFalse($actual->isEmpty());
        $actual->remove('value');
        self::assertTrue($actual->isEmpty());
    }

    public function testMetadataReadsStorageAfterReportingAndAllowsNestedUsage()
    {
        $old = new SessionBoundaryStorage();
        $replacement = new SessionBoundaryStorage();
        $indices = [];
        $session = new SessionBoundarySession($old, null, null, static function () use (&$session, &$indices, $replacement) {
            $indices[] = $session->getUsageIndex();
            $session->replaceStorage($replacement);
            if (1 === $session->getUsageIndex()) {
                $session->getMetadataBag();
            }
        });
        self::assertSame($replacement->metadata, $session->getMetadataBag());
        self::assertSame([1, 2], $indices);
        self::assertSame([], $old->calls);
        self::assertSame(['metadata', 'metadata'], $replacement->calls);
    }

    public function testInvalidationClearsBeforeVirtualMigrationAndKeepsLifetime()
    {
        $storage = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($storage);
        $storage->clearHook = static function () use ($session) { $session->migration = false; };
        self::assertFalse($session->invalidate(42));
        self::assertSame(['clear'], $storage->calls);
        self::assertSame([[true, 42, extension_loaded('symfony_rust')]], $session->migrations);
    }

    public function testClearFailureSkipsMigration()
    {
        $storage = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($storage);
        $storage->clearHook = static function () { throw new RuntimeException('clear failed'); };
        try {
            $session->invalidate();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('clear failed', $error->getMessage());
        }
        self::assertSame([], $session->migrations);
    }

    public function testSaveReportsThroughPrivateBagBeforeReadingReplacementStorage()
    {
        $old = new SessionBoundaryStorage();
        $replacement = new SessionBoundaryStorage();
        $bag = new SessionBoundaryAttribute();
        $session = new SessionBoundarySession($old, $bag);
        $bag->hook = static function () use ($session, $replacement) { $session->replaceStorage($replacement); };
        $session->save();
        self::assertSame([extension_loaded('symfony_rust')], $bag->reports);
        self::assertSame([], $old->calls);
        self::assertSame(['save'], $replacement->calls);
    }

    public function testReportFailurePreventsStorageSave()
    {
        $storage = new SessionBoundaryStorage();
        $bag = new SessionBoundaryAttribute();
        $session = new SessionBoundarySession($storage, $bag);
        $bag->hook = static function () { throw new RuntimeException('report failed'); };
        try {
            $session->save();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('report failed', $error->getMessage());
        }
        self::assertSame([], $storage->calls);
    }

    public function testSetIdUsesStrictComparisonAndReadsFreshStorage()
    {
        $old = new SessionBoundaryStorage();
        $replacement = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($old);
        $old->idHook = static function () use ($session, $replacement) { $session->replaceStorage($replacement); };
        $session->setId('00');
        self::assertSame(['id'], $old->calls);
        self::assertSame([['set-id', '00', extension_loaded('symfony_rust')]], $replacement->calls);
        $replacement->calls = [];
        $session->setId('00');
        self::assertSame(['id'], $replacement->calls);
    }

    public function testGetBagReturnsPlainAndWrappedBagsThroughVirtualLookup()
    {
        $storage = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($storage);
        $plain = new AttributeBag();
        $storage->returned = $plain;
        self::assertSame($plain, $session->getBag('plain'));
        $wrapper = new class extends AttributeBag {
            public SessionBagInterface $inner;
            public array $frames = [];

            public function getBag(): SessionBagInterface
            {
                $this->frames[] = SessionBoundarySession::nativeFrame();

                return $this->inner;
            }
        };
        $wrapper->inner = $plain;
        $storage->returned = $wrapper;
        self::assertSame($plain, $session->getBag('wrapped'));
        self::assertSame([extension_loaded('symfony_rust')], $wrapper->frames);
        self::assertSame([['bag', 'plain'], ['bag', 'wrapped']], $storage->calls);
    }

    public function testSaveSkipsReportingForAnotherAttributeBagImplementation()
    {
        $bag = $this->createStub(Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface::class);
        $bag->method('getName')->willReturn('custom');
        $storage = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($storage, $bag);
        $session->save();
        self::assertSame(['save'], $storage->calls);
    }

    public function testNullReporterStillCountsMetadataAndStartedEmptyChecks()
    {
        $storage = new SessionBoundaryStorage();
        $session = new SessionBoundarySession($storage);
        $session->started = true;
        self::assertTrue($session->isEmpty());
        self::assertSame($storage->metadata, $session->getMetadataBag());
        self::assertSame(2, $session->getUsageIndex());
    }

    public function testAttributeNameFailureKeepsThePublishedAttributeAndSkipsRegistration()
    {
        $attributes = new class extends AttributeBag {
            public function getName(): string
            {
                throw new RuntimeException('name failed');
            }
        };
        $session = (new ReflectionClass(SessionBoundarySession::class))->newInstanceWithoutConstructor();
        try {
            $session->__construct(new SessionBoundaryStorage(), $attributes);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('name failed', $error->getMessage());
        }
        self::assertSame($attributes, (new ReflectionProperty(Session::class, 'attributeBag'))->getValue($session));
        self::assertFalse((new ReflectionProperty(Session::class, 'attributeName'))->isInitialized($session));
        self::assertFalse((new ReflectionProperty(Session::class, 'flashName'))->isInitialized($session));
        self::assertSame([], $session->registrations);
    }

    public function testConstructorExceptionDoesNotRetainOmittedDefaultBags()
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach ([false, true] as $explicit) {
                SessionBoundaryThrowingSession::$first = null;
                $session = (new ReflectionClass(SessionBoundaryThrowingSession::class))->newInstanceWithoutConstructor();
                try {
                    $explicit ? $session->__construct(null, null, null) : $session->__construct();
                    self::fail('Expected registration failure.');
                } catch (RuntimeException $error) {
                    self::assertSame('registration failed', $error->getMessage());
                    self::assertSame($explicit, null !== SessionBoundaryThrowingSession::$first->get());
                }
                unset($error);
                self::assertNull(SessionBoundaryThrowingSession::$first->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }
}

class SessionBoundarySession extends Session
{
    public array $registrations = [];
    public array $startedFrames = [];
    public array $migrations = [];
    public bool $started = false;
    public bool $migration = true;
    private AttributeBag $attributeBag;

    public static function nativeFrame(): bool
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_session_') && 'symfony_rust_session_reporter' !== $frame['function']) {
                return true;
            }
        }

        return false;
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        $this->registrations[] = [$bag->getName(), $bag::class, (new ReflectionProperty(Session::class, 'flashName'))->isInitialized($this), (new ReflectionProperty(Session::class, 'attributeName'))->isInitialized($this), self::nativeFrame()];
    }

    public function isStarted(): bool
    {
        $this->startedFrames[] = self::nativeFrame();

        return $this->started;
    }

    public function migrate(bool $destroy = false, ?int $lifetime = null): bool
    {
        $this->migrations[] = [$destroy, $lifetime, self::nativeFrame()];

        return $this->migration;
    }

    public function replaceStorage(SessionStorageInterface $storage): void
    {
        $this->storage = $storage;
    }
}

class SessionBoundaryStorage extends MockArraySessionStorage
{
    public array $calls = [];
    public ?Closure $clearHook = null;
    public ?Closure $idHook = null;
    public SessionBagInterface $returned;
    public MetadataBag $metadata;

    public function __construct()
    {
        parent::__construct();
        $this->metadata = parent::getMetadataBag();
        $this->id = '0';
    }

    public function clear(): void
    {
        $this->calls[] = 'clear';
        ($this->clearHook ?? static function () {})();
    }

    public function save(): void
    {
        $this->calls[] = 'save';
    }

    public function getId(): string
    {
        $this->calls[] = 'id';
        ($this->idHook ?? static function () {})();

        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->calls[] = ['set-id', $id, SessionBoundarySession::nativeFrame()];
        parent::setId($id);
    }

    public function getBag(string $name): SessionBagInterface
    {
        $this->calls[] = ['bag', $name];

        return $this->returned;
    }

    public function getMetadataBag(): MetadataBag
    {
        $this->calls[] = 'metadata';

        return $this->metadata;
    }
}

class SessionBoundaryAttribute extends AttributeBag
{
    public array $reports = [];
    public ?Closure $hook = null;

    public function reportChangesWithoutSet(): void
    {
        $this->reports[] = SessionBoundarySession::nativeFrame();
        ($this->hook ?? static function () {})();
    }
}

class SessionBoundaryThrowingSession extends Session
{
    public static ?WeakReference $first = null;

    public function registerBag(SessionBagInterface $bag): void
    {
        if (!$bag instanceof FlashBag) {
            self::$first = WeakReference::create($bag);

            return;
        }
        (new ReflectionProperty(Session::class, 'attributeBag'))->setValue($this, new AttributeBag());
        throw new RuntimeException('registration failed');
    }
}
