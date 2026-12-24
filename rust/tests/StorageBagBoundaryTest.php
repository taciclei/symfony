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
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

use function Symfony\Component\HttpFoundation\Session\Storage\storage_bag_record;

final class StorageBagBoundaryTest extends TestCase
{
    private mixed $session;

    protected function setUp(): void
    {
        require_once __DIR__.'/Fixtures/StorageBagFunctions.php';
        $this->session = $_SESSION ?? null;
        $_SESSION = [];
        $GLOBALS['storage_bag_boundary'] = ['calls' => [], 'hooks' => [], 'native' => false];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        unset($GLOBALS['storage_bag_boundary']);
    }

    public function testRegistrationUsesTheNameAndRejectsAnAlreadyStartedStorage()
    {
        $storage = new StorageBagStorage();
        $bag = new StorageBagValue('one', 'data');
        $storage->registerBag($bag);
        self::assertSame(['one' => $bag], $storage->registered());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_bag_boundary']['native']);
        $storage->flags(true, false);
        $GLOBALS['storage_bag_boundary']['calls'] = [];
        try {
            $storage->registerBag($bag);
            self::fail('Expected failure.');
        } catch (LogicException $error) {
            self::assertSame('Cannot register a bag when the session is already started.', $error->getMessage());
        }
        self::assertSame([], $GLOBALS['storage_bag_boundary']['calls']);
    }

    public function testRegistrationPublishesIntoTheCurrentBagProperty()
    {
        $storage = new StorageBagStorage();
        $old = new StorageBagValue('old', 'old');
        $bag = new StorageBagValue('new', 'new');
        $storage->replaceBags(['old' => $old]);
        $GLOBALS['storage_bag_boundary']['hooks']['name:new'] = static function () use ($storage) { $storage->replaceBags(['kept' => true]); };
        $storage->registerBag($bag);
        self::assertSame(['kept' => true, 'new' => $bag], $storage->registered());
    }

    public static function provideLookup(): array
    {
        return [[true, true, []], [false, true, ['active', 'load']], [false, false, ['active', 'start']]];
    }

    #[DataProvider('provideLookup')]
    public function testLookupAttachesOrStartsBeforeReadingTheCurrentBag(bool $started, bool $active, array $calls)
    {
        $storage = new StorageBagStorage();
        $bag = new StorageBagValue('one', 'data');
        $replacement = new StorageBagValue('new', 'new');
        $storage->replaceBags(['one' => $bag]);
        $storage->flags($started, false);
        $storage->proxy()->active = $active;
        foreach (['load', 'start'] as $name) {
            $GLOBALS['storage_bag_boundary']['hooks'][$name] = static function () use ($storage, $replacement) { $storage->replaceBags(['one' => $replacement]); };
        }
        self::assertSame($started ? $bag : $replacement, $storage->getBag('one'));
        self::assertSame($calls, array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
        if (!$started) {
            self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_bag_boundary']['native']);
        }
    }

    public function testLookupUsesIssetAndRechecksStartedAfterTheHandler()
    {
        $storage = new StorageBagStorage();
        $storage->replaceBags(['missing' => null]);
        try {
            $storage->getBag('missing');
            self::fail('Expected failure.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The SessionBagInterface "missing" is not registered.', $error->getMessage());
        }
        self::assertSame([], $GLOBALS['storage_bag_boundary']['calls']);
        $bag = new StorageBagValue('one', 'one');
        $storage->replaceBags(['one' => $bag]);
        $GLOBALS['storage_bag_boundary']['hooks']['active'] = static function () use ($storage) { $storage->flags(true, false); };
        self::assertSame($bag, $storage->getBag('one'));
        self::assertSame(['active'], array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
    }

    public function testLookupRepeatsTheStartedReadForMagicProperties()
    {
        $storage = new class extends StorageBagStorage {
            public array $reads = [true, false];

            public function forgetStarted(): void
            {
                unset($this->started);
            }

            public function __get(string $name): mixed
            {
                return array_shift($this->reads);
            }
        };
        $bag = new StorageBagValue('one', 'data');
        $storage->replaceBags(['one' => $bag]);
        $storage->forgetStarted();
        self::assertSame($bag, $storage->getBag('one'));
        self::assertSame([], $storage->reads);
        self::assertSame(['start'], array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
    }

    public function testNativeCallbacksAreSensitiveParameters()
    {
        foreach (['register', 'bag', 'clear', 'load', 'save', 'restore'] as $name) {
            $function = 'symfony_rust_bag_storage_'.$name;
            $sensitive = function_exists($function) && [] !== (new ReflectionFunction($function))->getParameters()[0]->getAttributes(SensitiveParameter::class);
            self::assertSame(extension_loaded('symfony_rust'), $sensitive);
        }
    }

    public static function provideData(): array
    {
        return [[[], []], [['data' => null], []], [['data' => false], []], [['data' => '0'], []], [['data' => 42], []], [['data' => new stdClass()], []], [['data' => ['kept' => true]], ['kept' => true]], [[0 => ['zero' => true]], ['zero' => true], '0'], [["raw\xff" => ['bytes' => true]], ['bytes' => true], "raw\xff"]];
    }

    #[DataProvider('provideData')]
    public function testLoadingNormalizesEntriesAndPreservesTheirReferences(array $data, array $expected, string $key = 'data')
    {
        $storage = new StorageBagStorage();
        $bag = new StorageBagValue('one', $key);
        $storage->replaceBags([$bag]);
        $storage->flags(false, true);
        $storage->load($data);
        self::assertSame($expected, $bag->data);
        $bag->data['later'] = true;
        self::assertSame($expected + ['later' => true], $data[$key]);
        self::assertSame([true, false], $storage->state());
        self::assertSame(['merge', 'key:one', 'initialize:one', 'meta_key', 'meta_initialize'], array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_bag_boundary']['native']);
    }

    public function testDefaultLoadingBindsTheSessionGlobal()
    {
        $storage = new StorageBagStorage();
        $bag = new StorageBagValue('one', 'data');
        $storage->replaceBags([$bag]);
        $_SESSION = ['data' => ['kept' => true]];
        $storage->load();
        $bag->data['written'] = true;
        self::assertSame(['data' => ['kept' => true, 'written' => true], 'meta' => []], $_SESSION);
    }

    public function testNullArgumentBindingDoesNotReplaceTheCallersVariable()
    {
        $storage = new StorageBagStorage();
        $storage->replaceBags([new StorageBagValue('one', 'data')]);
        $_SESSION = ['data' => ['kept' => true]];
        $input = null;
        $storage->load($input);
        self::assertNull($input);
        self::assertSame(['data' => ['kept' => true], 'meta' => []], $_SESSION);
    }

    public function testNormalizationPreservesTypedReferenceErrors()
    {
        $storage = new StorageBagStorage();
        $storage->replaceBags([new StorageBagValue('one', 'data')]);
        $storage->flags(false, true);
        $holder = new class {
            public string $value = 'kept';
        };
        $data = ['data' => &$holder->value];
        try {
            $storage->load($data);
            self::fail('Expected failure.');
        } catch (TypeError $error) {
            self::assertStringContainsString('Cannot assign array to reference held by property', $error->getMessage());
        }
        self::assertSame('kept', $holder->value);
        self::assertSame([false, true], $storage->state());
    }

    public function testLoadingKeepsTheBagSnapshotWithLiveLaterReferences()
    {
        $storage = new StorageBagStorage();
        $first = new StorageBagValue('first', 'a');
        $later = new StorageBagValue('old', 'b');
        $replacement = new StorageBagValue('new', 'c');
        $storage->replaceBags([$first, &$later]);
        $GLOBALS['storage_bag_boundary']['hooks']['initialize:first'] = static function () use ($storage, &$later, $replacement) {
            $later = $replacement;
            $storage->replaceBags([]);
        };
        $data = [];
        $storage->load($data);
        self::assertSame(['a' => [], 'c' => [], 'meta' => []], $data);
        self::assertSame(['merge', 'key:first', 'initialize:first', 'key:new', 'initialize:new', 'meta_key', 'meta_initialize'], array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
    }

    public function testInitializationFailureKeepsEarlierWritesAndOldFlags()
    {
        $storage = new StorageBagStorage();
        $first = new StorageBagValue('first', 'a');
        $second = new StorageBagValue('second', 'b');
        $storage->replaceBags([$first, $second]);
        $storage->flags(false, true);
        $GLOBALS['storage_bag_boundary']['hooks']['initialize:second'] = static function () { throw new RuntimeException('Initialization failed.'); };
        $data = ['a' => ['kept' => true], 'b' => 'invalid'];
        try {
            $storage->load($data);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Initialization failed.', $error->getMessage());
        }
        self::assertSame(['a' => ['kept' => true], 'b' => []], $data);
        self::assertSame([false, true], $storage->state());
    }

    public function testClearUsesTheSnapshotThenResetsAndReloads()
    {
        $storage = new StorageBagStorage();
        $first = new StorageBagValue('first', 'a');
        $second = new StorageBagValue('second', 'b');
        $storage->replaceBags([$first, $second]);
        $_SESSION = ['kept' => true];
        $GLOBALS['storage_bag_boundary']['hooks']['clear:first'] = static function () use ($storage) { $storage->replaceBags([]); };
        $GLOBALS['storage_bag_boundary']['hooks']['load'] = static function () { self::assertSame([], $_SESSION); };
        $storage->clear();
        self::assertSame(['clear:first', 'clear:second', 'load'], array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_bag_boundary']['native']);
    }

    public function testClearFailureDoesNotResetTheGlobalOrReload()
    {
        $storage = new StorageBagStorage();
        $storage->replaceBags([new StorageBagValue('first', 'a'), new StorageBagValue('second', 'b')]);
        $_SESSION = ['kept' => true];
        $GLOBALS['storage_bag_boundary']['hooks']['clear:first'] = static function () { throw new RuntimeException('Clear failed.'); };
        try {
            $storage->clear();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Clear failed.', $error->getMessage());
        }
        self::assertSame(['kept' => true], $_SESSION);
        self::assertSame(['clear:first'], array_column($GLOBALS['storage_bag_boundary']['calls'], 0));
    }

    public static function provideSaves(): array
    {
        return [[null, null, null], [[], [], []], [['data' => []], [], []], [['data' => null, 'meta' => ['c' => 1]], [], []], [['data' => '0', 'meta' => ['c' => 1]], [], []], [['data' => ['x' => 1], 'empty' => [], 'meta' => ['c' => 1]], ['data' => ['x' => 1], 'meta' => ['c' => 1]], ['data' => ['x' => 1], 'empty' => [], 'meta' => ['c' => 1]]], [['data' => [], 'extra' => true, 'meta' => []], ['extra' => true, 'meta' => []], ['data' => [], 'extra' => true, 'meta' => []]], [[0 => ['c' => 1]], [0 => ['c' => 1]], [0 => ['c' => 1]], '0']];
    }

    #[DataProvider('provideSaves')]
    public function testSavePrunesForWritingAndRestoresOnlyNonemptySessions(mixed $data, mixed $written, mixed $restored, string $metadataKey = 'meta')
    {
        $storage = new StorageBagStorage($metadataKey);
        $storage->replaceBags([new StorageBagValue('one', 'data'), new StorageBagValue('empty', 'empty')]);
        $storage->flags(true, false);
        $_SESSION = $data;
        $storage->save();
        self::assertSame([['write', [$written]]], array_values(array_filter($GLOBALS['storage_bag_boundary']['calls'], static fn ($call) => 'write' === $call[0])));
        self::assertSame($restored, $_SESSION);
        self::assertSame([false, true], $storage->state());
        self::assertSame(['handler_set', 'write', 'handler_restore'], array_slice(array_column($GLOBALS['storage_bag_boundary']['calls'], 0), -3));
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_bag_boundary']['native']);
    }

    public function testSaveFailureRestoresDataAndHandlerWithoutClosingStorage()
    {
        $storage = new StorageBagStorage();
        $storage->replaceBags([new StorageBagValue('one', 'data')]);
        $storage->flags(true, false);
        $_SESSION = ['data' => [], 'meta' => [], 'other' => true];
        $original = $_SESSION;
        $GLOBALS['storage_bag_boundary']['hooks']['write'] = static function () {
            $_SESSION['during'] = true;
            throw new RuntimeException('Write failed.');
        };
        $previous = static fn () => false;
        set_error_handler($previous);
        try {
            try {
                $storage->save();
                self::fail('Expected failure.');
            } catch (RuntimeException $error) {
                self::assertSame('Write failed.', $error->getMessage());
            }
            self::assertSame($previous, set_error_handler($previous));
            restore_error_handler();
            self::assertSame($original, $_SESSION);
            self::assertSame([true, false], $storage->state());
        } finally {
            restore_error_handler();
        }
    }

    public function testRestorationKeepsSharedNestedReferences()
    {
        $storage = new StorageBagStorage();
        $storage->replaceBags([new StorageBagValue('one', 'data'), new StorageBagValue('empty', 'empty')]);
        $shared = ['value' => 1];
        $_SESSION = ['data' => &$shared, 'empty' => []];
        $GLOBALS['storage_bag_boundary']['hooks']['write'] = static function () use (&$shared) {
            $shared['value'] = 2;
            $_SESSION = ['during' => true];
        };
        $storage->save();
        self::assertSame(['data' => ['value' => 2], 'empty' => []], $_SESSION);
        $shared['later'] = true;
        self::assertSame(['value' => 2, 'later' => true], $_SESSION['data']);
    }

    public function testEmptyWriteResultSkipsRestorationEvenAfterFailure()
    {
        $storage = new StorageBagStorage();
        $storage->flags(true, false);
        $_SESSION = ['kept' => true];
        $GLOBALS['storage_bag_boundary']['hooks']['write'] = static function () {
            $_SESSION = [];
            throw new RuntimeException('Write failed.');
        };
        try {
            $storage->save();
            self::fail('Expected failure.');
        } catch (RuntimeException) {
        }
        self::assertSame([], $_SESSION);
        self::assertSame([true, false], $storage->state());
    }

    public function testNamespaceKeyResultUsesStrictIdentityAndKeepsItsMutation()
    {
        $storage = new StorageBagStorage('0');
        $_SESSION = ['meta' => []];
        $GLOBALS['storage_bag_boundary']['keys'] = static function () {
            $_SESSION = [0 => ['new' => true]];

            return ['0'];
        };
        $storage->save();
        self::assertSame([], $_SESSION);
        self::assertSame([['write', [[]]]], array_values(array_filter($GLOBALS['storage_bag_boundary']['calls'], static fn ($call) => 'write' === $call[0])));
    }
}

class StorageBagStorage extends NativeSessionStorage
{
    public function __construct(string $metadataKey = 'meta')
    {
        $this->metadataBag = new StorageBagMetadata($metadataKey);
        $this->saveHandler = new StorageBagProxy();
    }

    public function replaceBags(array $bags): void
    {
        $this->bags = $bags;
    }

    public function registered(): array
    {
        return $this->bags;
    }

    public function flags(bool $started, bool $closed): void
    {
        $this->started = $started;
        $this->closed = $closed;
    }

    public function state(): array
    {
        return [$this->started, $this->closed];
    }

    public function proxy(): StorageBagProxy
    {
        return $this->saveHandler;
    }

    public function start(): bool
    {
        storage_bag_record('start');

        return true;
    }

    public function load(?array &$data = null): void
    {
        parent::loadSession($data);
    }

    protected function loadSession(?array &$session = null): void
    {
        storage_bag_record('load');
    }
}

class StorageBagValue implements SessionBagInterface
{
    public array $data = [];

    public function __construct(private string $name, private string $key)
    {
    }

    public function getName(): string
    {
        storage_bag_record('name:'.$this->name);

        return $this->name;
    }

    public function getStorageKey(): string
    {
        storage_bag_record('key:'.$this->name);

        return $this->key;
    }

    public function initialize(array &$array): void
    {
        $this->data = &$array;
        storage_bag_record('initialize:'.$this->name);
    }

    public function clear(): mixed
    {
        storage_bag_record('clear:'.$this->name);
        $this->data = [];

        return null;
    }
}

class StorageBagMetadata extends MetadataBag
{
    public function getStorageKey(): string
    {
        storage_bag_record('meta_key');

        return parent::getStorageKey();
    }

    public function initialize(array &$array): void
    {
        storage_bag_record('meta_initialize');
    }
}

class StorageBagProxy extends AbstractProxy
{
    public bool $active = false;

    public function isActive(): bool
    {
        storage_bag_record('active');

        return $this->active;
    }
}
