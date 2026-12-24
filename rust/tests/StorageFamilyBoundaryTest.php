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
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\PhpBridgeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

function storage_family_event(string $name, mixed $value = null): mixed
{
    $state = &$GLOBALS['storage_family_boundary'];
    $state['events'][] = [$name, $value];
    foreach (debug_backtrace() as $frame) {
        if (preg_match('/^symfony_rust_(mock_|bridge_storage_|factory_storage_)/', $frame['function'])) {
            $state['native'] = true;
            $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }

    return isset($state['hooks'][$name]) ? ($state['hooks'][$name])($value) : null;
}

final class StorageFamilyBoundaryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $GLOBALS['storage_family_boundary'] = ['events' => [], 'hooks' => [], 'native' => false];
        $this->directory = sys_get_temp_dir().'/symfony-storage-family-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') as $path) {
            unlink($path);
        } rmdir($this->directory);
        unset($GLOBALS['storage_family_boundary']);
    }

    public function testIdentifierAssignmentUsesTheScopedPropertyHook()
    {
        $storage = new StorageFamilyHooked();
        $storage->setId("raw\xff");
        self::assertSame("raw\xff", $storage->getId());
        self::assertSame([['id-write', "raw\xff"]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
    }

    public function testSaveKeepsTheOriginalPropertyWriteOrder()
    {
        $storage = new StorageFamilyHooked();
        $storage->arm();
        $GLOBALS['storage_family_boundary']['events'] = [];
        $storage->save();
        self::assertSame([['closed-write', false], ['started-write', false]], $GLOBALS['storage_family_boundary']['events']);
        self::assertFalse($storage->isStarted());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
    }

    public function testOpeningFailureDoesNotWriteTheStoppedFlag()
    {
        $storage = new StorageFamilyHooked();
        $storage->arm();
        $GLOBALS['storage_family_boundary']['events'] = [];
        $GLOBALS['storage_family_boundary']['hooks']['closed-write'] = static fn () => throw new RuntimeException('Open failed.');
        try {
            $storage->save();
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Open failed.', $e->getMessage());
        }
        self::assertTrue($storage->isStarted());
        self::assertSame([['closed-write', false]], $GLOBALS['storage_family_boundary']['events']);
    }

    public function testArrayLoadInitializesAnUnsetDataProperty()
    {
        $storage = new StorageFamilyArray();
        $bag = new StorageFamilyBag('bag');
        $storage->bags([$bag]);
        $storage->unsetData();
        $storage->actualLoad();
        self::assertSame([], $bag->data);
        self::assertTrue($storage->isStarted());
    }

    public function testBridgeMetadataFailurePreventsHandlerSelection()
    {
        $GLOBALS['storage_family_boundary']['hooks']['metadata'] = static fn () => throw new RuntimeException('Metadata failed.');
        try {
            new StorageFamilyBridge();
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Metadata failed.', $e->getMessage());
        }
        self::assertSame([['metadata', null]], $GLOBALS['storage_family_boundary']['events']);
    }

    public static function provideStarts(): array
    {
        return [[false, '', true], [false, '0', true], [false, "raw\xff", false], [true, 'kept', false]];
    }

    #[DataProvider('provideStarts')]
    public function testArrayStartPreservesTruthinessAndVirtualLoading(bool $started, string $id, bool $generated)
    {
        $storage = new StorageFamilyArray();
        $storage->state($started, true, $id);
        self::assertTrue($storage->start());
        self::assertSame($generated ? 'generated' : $id, $storage->getId());
        self::assertSame($started ? [] : ($generated ? [['generate', null], ['load', null]] : [['load', null]]), $GLOBALS['storage_family_boundary']['events']);
        self::assertSame([true, $started], $storage->flags());
        self::assertSame(!$started && extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
    }

    public function testFailedLoadingLeavesTheNewIdentifierPublished()
    {
        $storage = new StorageFamilyArray();
        $storage->state(false, true, '');
        $GLOBALS['storage_family_boundary']['hooks']['load'] = static fn () => throw new RuntimeException('Load failed.');
        try {
            $storage->start();
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Load failed.', $e->getMessage());
        }
        self::assertSame('generated', $storage->getId());
        self::assertSame([false, true], $storage->flags());
    }

    public static function provideFlags(): array
    {
        return [[false, false], [false, true], [true, true], [true, false]];
    }

    #[DataProvider('provideFlags')]
    public function testArraySaveRequiresStartedAndOpen(bool $started, bool $closed)
    {
        $storage = new StorageFamilyArray();
        $storage->state($started, $closed, 'id');
        if (!$started || $closed) {
            try {
                $storage->save();
                self::fail('Expected failure.');
            } catch (RuntimeException $e) {
                self::assertSame('Trying to save a session that was not started yet or was already closed.', $e->getMessage());
            }
            self::assertSame([$started, $closed], $storage->flags());
        } else {
            $storage->save();
            self::assertSame([false, false], $storage->flags());
        }
    }

    public static function provideDestroy(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('provideDestroy')]
    public function testArrayRegenerationStampsBeforeGeneratingAndIgnoresDestroy(bool $destroy)
    {
        $storage = new StorageFamilyArray();
        $storage->state(true, false, 'old');
        self::assertTrue($storage->regenerate($destroy, 0));
        self::assertSame([['stamp', 0], ['generate', null]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame('generated', $storage->getId());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
    }

    public function testGenerationFailureLeavesTheOldIdentifierAfterStamping()
    {
        $storage = new StorageFamilyArray();
        $storage->state(true, false, 'old');
        $GLOBALS['storage_family_boundary']['hooks']['generate'] = static fn () => throw new RuntimeException('Generate failed.');
        try {
            $storage->regenerate(true, 17);
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Generate failed.', $e->getMessage());
        }
        self::assertSame([['stamp', 17], ['generate', null]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame('old', $storage->getId());
    }

    public function testGetBagReadsItsReplacementAfterVirtualStart()
    {
        $storage = new StorageFamilyArray();
        $first = new StorageFamilyBag('bag');
        $second = new StorageFamilyBag('second');
        $storage->bags(['bag' => $first]);
        $GLOBALS['storage_family_boundary']['hooks']['load'] = static function () use ($storage, $second) { $storage->bags(['bag' => $second]); };
        self::assertSame($second, $storage->getBag('bag'));
        self::assertTrue($storage->isStarted());
    }

    public function testMissingAndNullBagsDoNotStartStorage()
    {
        $storage = new StorageFamilyArray();
        $storage->bags(['null' => null]);
        foreach (['missing', 'null'] as $name) {
            try {
                $storage->getBag($name);
                self::fail('Expected failure.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('The SessionBagInterface "'.$name.'" is not registered.', $e->getMessage());
            }
        }
        self::assertFalse($storage->isStarted());
        self::assertSame([], $GLOBALS['storage_family_boundary']['events']);
    }

    public function testArrayLoadPreservesExistingReferencesAndInitializesOnlyNullEntries()
    {
        $storage = new StorageFamilyArray();
        $bag = new StorageFamilyBag('bag');
        $value = ['kept' => 1];
        $storage->bags(['bag' => $bag]);
        $storage->setSessionData(['bag' => &$value]);
        $storage->actualLoad();
        $bag->data['added'] = 2;
        self::assertSame(['kept' => 1, 'added' => 2], $value);
        self::assertSame([true, false], $storage->flags());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
        $storage->setSessionData(['bag' => null]);
        $storage->actualLoad();
        self::assertSame([], $bag->data);
    }

    public function testArrayLoadDoesNotReplaceMalformedExistingData()
    {
        $storage = new StorageFamilyArray();
        $storage->bags(['bag' => new StorageFamilyBag('bag')]);
        $storage->setSessionData(['bag' => false]);
        try {
            $storage->actualLoad();
            self::fail('Expected failure.');
        } catch (TypeError $e) {
            self::assertStringContainsString('Argument #1 ($array) must be of type array, false given', $e->getMessage());
        }
        self::assertFalse($storage->isStarted());
        self::assertSame(['bag' => false], $storage->data());
    }

    public function testArrayClearUsesItsSnapshotBeforeResetAndReload()
    {
        $storage = new StorageFamilyArray();
        $first = new StorageFamilyBag('first');
        $second = new StorageFamilyBag('second');
        $replacement = new StorageFamilyBag('replacement');
        $storage->bags([$first, &$second]);
        $storage->setSessionData(['unrelated' => 1]);
        $GLOBALS['storage_family_boundary']['hooks']['clear:first'] = static function () use ($storage, &$second, $replacement) {
            $second = $replacement;
            $storage->bags([]);
        };
        $storage->clear();
        self::assertSame([['clear:first', null], ['clear:replacement', null], ['load', null]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame([], $storage->data());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
    }

    public function testClearFailurePreservesDataAndSkipsReload()
    {
        $storage = new StorageFamilyArray();
        $storage->bags([new StorageFamilyBag('first'), new StorageFamilyBag('second')]);
        $storage->setSessionData(['keep' => 1]);
        $GLOBALS['storage_family_boundary']['hooks']['clear:first'] = static fn () => throw new RuntimeException('Clear failed.');
        try {
            $storage->clear();
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Clear failed.', $e->getMessage());
        }
        self::assertSame([['clear:first', null]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame(['keep' => 1], $storage->data());
    }

    public function testBridgeConstructionAndStartUseTheOriginalVirtualOrder()
    {
        $bridge = new StorageFamilyBridge();
        self::assertSame([['metadata', null], ['handler', null]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
        $GLOBALS['storage_family_boundary']['events'] = [];
        $GLOBALS['storage_family_boundary']['native'] = false;
        self::assertTrue($bridge->start());
        self::assertTrue($bridge->start());
        self::assertSame([['bridge-load', null]], $GLOBALS['storage_family_boundary']['events']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
    }

    public function testBridgeClearPreservesUnrelatedSessionData()
    {
        $old = $_SESSION ?? null;
        $_SESSION = ['foreign' => 'kept'];
        try {
            $bridge = new StorageFamilyBridge();
            $bridge->bags([new StorageFamilyBag('first'), new StorageFamilyBag('second')]);
            $GLOBALS['storage_family_boundary']['events'] = [];
            $GLOBALS['storage_family_boundary']['native'] = false;
            $bridge->clear();
            self::assertSame([['clear:first', null], ['clear:second', null], ['bridge-load', null]], $GLOBALS['storage_family_boundary']['events']);
            self::assertSame(['foreign' => 'kept'], $_SESSION);
            self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
        } finally {
            if (null === $old) {
                unset($_SESSION);
            } else {
                $_SESSION = $old;
            }
        }
    }

    public static function provideIds(): array
    {
        return [['', ''], ['0', '0'], ['valid,-ID', 'valid,-ID'], ['../escape', ''], ["bad\0id", ''], ["id\n", ''], [str_repeat('x', 246), str_repeat('x', 246)], [str_repeat('x', 247), '']];
    }

    #[DataProvider('provideIds')]
    public function testFileIdentifiersKeepTheOriginalByteAndLengthRules(string $id, string $expected)
    {
        $storage = new MockFileSessionStorage($this->directory);
        $storage->setId($id);
        self::assertSame($expected, $storage->getId());
    }

    public function testMockFilesPersistClearAndDeleteWithoutStartingPhpSessions()
    {
        $status = session_status();
        $storage = new StorageFamilyFile($this->directory);
        $bag = new StorageFamilyBag('bag');
        $storage->registerBag($bag);
        $storage->setId('known');
        $storage->start();
        $bag->data['value'] = 42;
        $storage->save();
        self::assertSame(['value' => 42], unserialize(file_get_contents($this->directory.'/known.mocksess'))['bag']);
        self::assertFalse($storage->isStarted());
        $storage->start();
        self::assertSame(['value' => 42], $bag->data);
        $storage->clear();
        $storage->save();
        self::assertFileDoesNotExist($this->directory.'/known.mocksess');
        self::assertSame($status, session_status());
    }

    public function testFileRegenerationDestroysOnlyWhenRequested()
    {
        $storage = new StorageFamilyFile($this->directory);
        $storage->setId('old');
        $storage->start();
        $storage->setSessionData(['kept' => ['x' => 1]]);
        $storage->save();
        $storage->start();
        $storage->regenerate(false);
        self::assertFileExists($this->directory.'/old.mocksess');
        $storage->save();
        $current = $storage->getId();
        $storage->start();
        $storage->regenerate(true);
        self::assertFileDoesNotExist($this->directory.'/'.$current.'.mocksess');
        self::assertSame(['x' => 1], $storage->data()['kept']);
    }

    public function testSerializationFailureStillPublishesPrunedDataAndLeavesStorageStarted()
    {
        $storage = new StorageFamilyFile($this->directory);
        $storage->start();
        $storage->registerBag(new StorageFamilyBag('empty'));
        $storage->setSessionData(['empty' => [], 'bad' => new StorageFamilySerializationFailure()]);
        try {
            $storage->save();
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Serialize failed.', $e->getMessage());
        }
        self::assertArrayNotHasKey('empty', $storage->data());
        self::assertTrue($storage->isStarted());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['storage_family_boundary']['native']);
        self::assertSame([], glob($this->directory.'/*'));
    }

    public function testPruningFailureDoesNotPublishTheLocalSnapshot()
    {
        $storage = new StorageFamilyFile($this->directory);
        $storage->start();
        $storage->registerBag(new StorageFamilyBag('empty'));
        $storage->registerBag(new StorageFamilyBag('bad'));
        $storage->setSessionData(['empty' => []]);
        $GLOBALS['storage_family_boundary']['hooks']['key:bad'] = static fn () => throw new RuntimeException('Key failed.');
        try {
            $storage->save();
            self::fail('Expected failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Key failed.', $e->getMessage());
        }
        self::assertSame(['empty' => []], $storage->data());
        self::assertTrue($storage->isStarted());
    }
}
class StorageFamilyArray extends MockArraySessionStorage
{
    public function __construct()
    {
        parent::__construct('MOCK', new StorageFamilyMetadata());
    }

    public function state(bool $started, bool $closed, string $id): void
    {
        $this->started = $started;
        $this->closed = $closed;
        $this->id = $id;
    }

    public function flags(): array
    {
        return [$this->started, $this->closed];
    }

    public function bags(array $bags): void
    {
        $this->bags = $bags;
    }

    public function data(): array
    {
        return $this->data;
    }

    public function actualLoad(): void
    {
        parent::loadSession();
    }

    public function unsetData(): void
    {
        unset($this->data);
    }

    protected function generateId(): string
    {
        storage_family_event('generate');

        return 'generated';
    }

    protected function loadSession(): void
    {
        storage_family_event('load');
        $this->started = true;
        $this->closed = false;
    }
}
class StorageFamilyFile extends MockFileSessionStorage
{
    public function data(): array
    {
        return $this->data;
    }
}
class StorageFamilyMetadata extends MetadataBag
{
    public function stampNew(?int $lifetime = null): void
    {
        storage_family_event('stamp', $lifetime);
    }
}
class StorageFamilyBag implements SessionBagInterface
{
    public array $data = [];

    public function __construct(private string $name)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStorageKey(): string
    {
        storage_family_event('key:'.$this->name);

        return $this->name;
    }

    public function initialize(array &$array): void
    {
        storage_family_event('initialize:'.$this->name);
        $this->data = &$array;
    }

    public function clear(): mixed
    {
        storage_family_event('clear:'.$this->name);
        $this->data = [];

        return null;
    }
}
class StorageFamilyBridge extends PhpBridgeSessionStorage
{
    public function setMetadataBag(?MetadataBag $bag): void
    {
        storage_family_event('metadata', $bag);
        parent::setMetadataBag($bag);
    }

    public function setSaveHandler(AbstractProxy|SessionHandlerInterface|null $handler = null): void
    {
        storage_family_event('handler', $handler);
    }

    public function bags(array $bags): void
    {
        $this->bags = $bags;
    }

    protected function loadSession(?array &$session = null): void
    {
        storage_family_event('bridge-load');
        $this->started = true;
    }
}
class StorageFamilySerializationFailure
{
    public function __serialize(): array
    {
        storage_family_event('serialize');
        throw new RuntimeException('Serialize failed.');
    }
}

class StorageFamilyHooked extends MockArraySessionStorage
{
    protected string $id = '' {
        set { storage_family_event('id-write', $value); $this->id = $value; }
    }
    protected bool $started = false {
        set { storage_family_event('started-write', $value); $this->started = $value; }
    }
    protected bool $closed = false {
        set { storage_family_event('closed-write', $value); $this->closed = $value; }
    }

    public function arm(): void
    {
        $this->started = true;
        $this->closed = false;
    }
}
