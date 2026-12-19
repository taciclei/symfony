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
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;

final class FlashBagBoundaryTest extends TestCase
{
    public static function provideBags(): array
    {
        return [[FlashBag::class], [AutoExpireFlashBag::class]];
    }

    #[DataProvider('provideBags')]
    public function testPresenceUsesTruthinessWithoutDroppingEmptyOrNullKeys(string $class)
    {
        $values = ['null' => null, 'empty' => [], 'false' => false, 'zero' => 0, 'text-zero' => '0', 'text-empty' => '', 'nested' => [null], 'scalar' => 'message', 0 => ['numeric'], "\0\xff" => ['binary']];
        $data = AutoExpireFlashBag::class === $class ? ['new' => $values] : $values;
        $bag = new $class();
        $bag->initialize($data);
        foreach (['null', 'empty', 'false', 'zero', 'text-zero', 'text-empty', 'missing'] as $key) {
            self::assertFalse($bag->has($key));
            self::assertSame(['default'], $bag->get($key, ['default']));
        }
        foreach (['nested', 'scalar', '0', "\0\xff"] as $key) {
            self::assertTrue($bag->has($key));
        }
        self::assertSame(array_keys($values), $bag->keys());
        self::assertSame($values, $bag->peekAll());
    }

    #[DataProvider('provideBags')]
    public function testScalarMessagesAreRemovedBeforeTheTypedReturnFails(string $class)
    {
        $data = AutoExpireFlashBag::class === $class ? ['new' => ['item' => 'message']] : ['item' => 'message'];
        $bag = new $class();
        $bag->initialize($data);
        try {
            $bag->get('item');
            self::fail('Scalar message must fail the array return type.');
        } catch (TypeError $error) {
            self::assertSame($class.'::get(): Return value must be of type array, string returned', $error->getMessage());
        }
        self::assertSame([], $bag->peekAll());
    }

    #[DataProvider('provideBags')]
    public function testReadAndConsumeKeepArrayReferencesAndObjectIdentity(string $class)
    {
        $value = 'before';
        $object = new stdClass();
        $values = ['item' => [&$value, $object]];
        $data = AutoExpireFlashBag::class === $class ? ['new' => $values] : $values;
        $bag = new $class();
        $bag->initialize($data);
        $peek = $bag->peek('item');
        $get = $bag->get('item');
        $value = 'after';
        self::assertSame(['after', $object], $peek);
        self::assertSame($peek, $get);
        self::assertSame([], $bag->peekAll());
    }

    public function testPeekAndGetCallVirtualHasBeforeReadingFreshState()
    {
        $bag = new class extends FlashBag {
            public array $calls = [];

            public function has(string $type): bool
            {
                $this->calls[] = [$type, in_array('symfony_rust_flash_peek', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true), in_array('symfony_rust_flash_get', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $this->set($type, 'fresh');

                return true;
            }
        };
        $data = ['item' => ['old']];
        $bag->initialize($data);
        self::assertSame(['fresh'], $bag->peek('item'));
        self::assertSame(['fresh'], $bag->get('item'));
        self::assertSame([], $data);
        self::assertSame([['item', extension_loaded('symfony_rust'), false], ['item', false, extension_loaded('symfony_rust')]], $bag->calls);
    }

    public function testAutoGetChecksIssetAfterVirtualHasAndLeavesNullUntouched()
    {
        $bag = new class extends AutoExpireFlashBag {
            public array $calls = [];

            public function has(string $type): bool
            {
                $this->calls[] = [$type, in_array('symfony_rust_flash_get', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return true;
            }
        };
        $data = ['new' => ['null' => null]];
        $bag->initialize($data);
        self::assertSame(['default'], $bag->get('null', ['default']));
        self::assertSame(['default'], $bag->get('missing', ['default']));
        self::assertSame(['null' => null], $data['display']);
        self::assertSame([['null', extension_loaded('symfony_rust')], ['missing', extension_loaded('symfony_rust')]], $bag->calls);
    }

    public function testNormalGetDoesNotAddAnIssetGuardAfterVirtualHas()
    {
        $bag = new class extends FlashBag {
            public function has(string $type): bool
            {
                return true;
            }
        };
        $data = ['null' => null];
        $bag->initialize($data);
        try {
            $bag->get('null', ['default']);
            self::fail('Null must fail the array return type.');
        } catch (TypeError $error) {
            self::assertStringEndsWith('::get(): Return value must be of type array, null returned', $error->getMessage());
        }
        self::assertSame([], $data);
    }

    public function testAllCallsVirtualPeekAllBeforeClearingFreshState()
    {
        $bag = new class extends FlashBag {
            public array $calls = [];

            public function peekAll(): array
            {
                $this->calls[] = in_array('symfony_rust_flash_all', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
                $this->add('new', 'from-hook');

                return ['selected' => ['from-hook']];
            }
        };
        $data = ['old' => ['message']];
        $bag->initialize($data);
        self::assertSame(['selected' => ['from-hook']], $bag->all());
        self::assertSame([], $data);
        self::assertSame([extension_loaded('symfony_rust')], $bag->calls);
    }

    public function testAllStopsBeforeClearingIfVirtualPeekAllThrows()
    {
        $bag = new class extends FlashBag {
            public function peekAll(): array
            {
                $this->add('new', 'from-hook');
                throw new RuntimeException('Peek failed.');
            }
        };
        $data = ['old' => ['message']];
        $bag->initialize($data);
        try {
            $bag->all();
            self::fail('Peek must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Peek failed.', $error->getMessage());
        }
        self::assertSame(['old' => ['message'], 'new' => ['from-hook']], $data);
    }

    public function testAutoAllBypassesPeekAllAndPreservesNewMessages()
    {
        $bag = new class extends AutoExpireFlashBag {
            public function peekAll(): array
            {
                throw new LogicException('Virtual peek must not run.');
            }
        };
        $data = ['new' => ['old' => ['message']]];
        $bag->initialize($data);
        $bag->add('next', 'fresh');
        self::assertSame(['old' => ['message']], $bag->all());
        self::assertSame(['new' => ['next' => ['fresh']], 'display' => []], $data);
    }

    public function testAutoInitializationPublishesDisplayBeforeClearingNew()
    {
        $bag = new AutoExpireFlashBag();
        $calls = [];
        $data = ['new' => ['next' => ['message']]];
        $data['display'] = [new class($data, $calls) {
            public function __construct(public array &$data, public array &$calls)
            {
            }

            public function __destruct()
            {
                $this->calls[] = [$this->data['display'], $this->data['new'], in_array('symfony_rust_flash_initialize', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $this->data['new'] = ['reentrant' => ['discarded']];
            }
        }];
        $bag->initialize($data);
        self::assertSame([[['next' => ['message']], ['next' => ['message']], extension_loaded('symfony_rust')]], $calls);
        self::assertSame(['new' => [], 'display' => ['next' => ['message']]], $data);
        $bag->initialize($data);
        self::assertSame(['new' => [], 'display' => []], $data);
    }

    public function testAutoInitializationKeepsPartialPublicationOnDestructionFailure()
    {
        $bag = new AutoExpireFlashBag();
        $data = ['new' => ['next' => ['message']], 'display' => [new class {
            public function __destruct()
            {
                throw new RuntimeException('Release failed.');
            }
        }]];
        try {
            $bag->initialize($data);
            self::fail('Release must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Release failed.', $error->getMessage());
        }
        self::assertSame(['new' => ['next' => ['message']], 'display' => ['next' => ['message']]], $data);
        $data['display']['external'] = ['changed'];
        self::assertSame($data['display'], $bag->peekAll());
    }

    public function testAutoInitializationWithoutNewClearsDisplayAndKeepsOtherKeys()
    {
        $bag = new AutoExpireFlashBag();
        $data = ['display' => ['old' => ['message']], 'metadata' => 7];
        $bag->initialize($data);
        self::assertSame(['display' => [], 'metadata' => 7, 'new' => []], $data);
        $data['new'] = ['next' => ['external']];
        $bag->initialize($data);
        self::assertSame(['display' => ['next' => ['external']], 'metadata' => 7, 'new' => []], $data);
    }

    public function testAutoInitializationPreservesNullNewAndPeekAllDistinguishesMissing()
    {
        $bag = new AutoExpireFlashBag();
        $data = ['new' => null];
        $bag->initialize($data);
        self::assertSame(['new' => [], 'display' => null], $data);
        try {
            $bag->peekAll();
            self::fail('Null display must fail the array return type.');
        } catch (TypeError $error) {
            self::assertSame(AutoExpireFlashBag::class.'::peekAll(): Return value must be of type array, null returned', $error->getMessage());
        }
        unset($data['display']);
        self::assertSame([], $bag->peekAll());
    }

    public function testAutoHasRetainsTheEngineErrorForMalformedDisplay()
    {
        $bag = new AutoExpireFlashBag();
        $data = ['new' => false];
        $bag->initialize($data);
        try {
            $bag->has('item');
            self::fail('False display must fail array_key_exists.');
        } catch (TypeError $error) {
            self::assertSame('array_key_exists(): Argument #2 ($array) must be of type array, false given', $error->getMessage());
        }
        self::assertSame(['new' => [], 'display' => false], $data);
    }

    public function testAllReleasesSelectedValuesWhenClearingThrows()
    {
        $weak = null;
        $bag = new class($weak) extends FlashBag {
            public function __construct(public ?WeakReference &$weak)
            {
                parent::__construct();
            }

            public function peekAll(): array
            {
                $value = new stdClass();
                $this->weak = WeakReference::create($value);

                return [$value];
            }
        };
        $data = [new class {
            public function __destruct()
            {
                throw new RuntimeException('Release failed.');
            }
        }];
        $bag->initialize($data);
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $bag->all();
                self::fail('Release must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Release failed.', $error->getMessage());
                self::assertNull($weak->get());
                self::assertSame([], $data);
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }
}
