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

final class AttributeBagBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        AttributeBoundaryValue::$hook = AttributeBoundaryValue::$hydrated = null;
    }

    #[DataProvider('provideModes')]
    public function testIsolationDisablesDebugAfterPromotedFlagsAreAssigned(bool $isolate, bool $debug)
    {
        $bag = new AttributeBag('storage', $isolate, $debug);
        self::assertSame($isolate, (new ReflectionProperty(AttributeBag::class, 'isolate'))->getValue($bag));
        self::assertSame($debug && !$isolate, (new ReflectionProperty(AttributeBag::class, 'debug'))->getValue($bag));
    }

    public static function provideModes(): array
    {
        return [[false, false], [false, true], [true, false], [true, true]];
    }

    public function testNullAndBinaryKeysDoNotCallAnOverriddenHasMethod()
    {
        $bag = new class extends AttributeBag {
            public function has(string $name): bool
            {
                throw new LogicException('Virtual has must not run.');
            }
        };
        $value = new stdClass();
        $default = new stdClass();
        $data = ['null' => null, 0 => 'zero', "\0\xff" => $value];
        $bag->initialize($data);
        self::assertNull($bag->get('null', $default));
        self::assertSame('zero', $bag->get('0'));
        self::assertSame($value, $bag->get("\0\xff"));
        self::assertSame($default, $bag->get('missing', $default));
        self::assertNull($bag->remove('null'));
        self::assertArrayNotHasKey('null', $data);
    }

    public function testSetReadsDebugAfterTheDisplacedValueIsDestroyed()
    {
        $bag = new AttributeBag();
        $calls = [];
        $data = ['item' => new class($bag, $calls) {
            public function __construct(public AttributeBag $bag, public array &$calls)
            {
            }

            public function __destruct()
            {
                (new ReflectionProperty(AttributeBag::class, 'debug'))->setValue($this->bag, true);
                $this->calls[] = [(new ReflectionProperty(AttributeBag::class, 'attributes'))->getValue($this->bag)['item'], in_array('symfony_rust_attribute_set', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
            }
        }];
        $bag->initialize($data);
        $bag->set('item', 3);
        self::assertSame([[3, extension_loaded('symfony_rust')]], $calls);
        self::assertSame(['item' => null], (new ReflectionProperty(AttributeBag::class, 'payloads'))->getValue($bag));
    }

    public function testIsolatedSetKeepsOldStateWhenSerializationThrows()
    {
        $bag = new AttributeBag('storage', true);
        $data = [];
        $bag->initialize($data);
        $old = new AttributeBoundaryValue(1);
        $bag->set('item', $old);
        $stored = $data['item'];
        AttributeBoundaryValue::$hook = static function () { throw new RuntimeException('Serialize failed.'); };
        try {
            $bag->set('item', new AttributeBoundaryValue(2));
            self::fail('Serialization must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Serialize failed.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_attribute_set', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame($stored, $data['item']);
        self::assertSame($old, $bag->get('item'));
    }

    public function testIsolatedLookupRetainsItsCachedValueAfterExternalWrites()
    {
        $calls = [];
        $source = new AttributeBoundaryValue(1);
        $data = ['item' => $source];
        $bag = new AttributeBag('storage', true);
        $bag->initialize($data);
        AttributeBoundaryValue::$hook = static function ($value) use (&$calls) { $calls[] = [$value->number, in_array('symfony_rust_attribute_isolated', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)]; };
        $copy = $bag->get('item');
        $data['item'] = new AttributeBoundaryValue(2);
        self::assertNotSame($source, $copy);
        self::assertSame($copy, $bag->get('item'));
        self::assertSame([[1, extension_loaded('symfony_rust')]], $calls);
        self::assertSame($copy, $bag->remove('item'));
        self::assertSame([], $data);
    }

    public function testCachedNullIsPresentAndMissingRemovalKeepsStaleIsolatedValues()
    {
        $bag = new AttributeBag('storage', true);
        $data = ['item' => new stdClass()];
        $bag->initialize($data);
        (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($bag, ['item' => null]);
        self::assertNull($bag->get('item'));
        self::assertSame(['item' => null], $bag->all());
        unset($data['item']);
        self::assertNull($bag->remove('item'));
        self::assertSame(['item' => null], $bag->clear());
        self::assertSame([], $data);
    }

    public function testScalarSetDropsThePreviouslyIsolatedCopy()
    {
        $bag = new AttributeBag('storage', true);
        $data = ['item' => new stdClass()];
        $bag->initialize($data);
        $bag->get('item');
        $bag->set('item', 7);
        self::assertSame(7, $bag->get('item'));
        self::assertSame(['item' => 7], $data);
        self::assertSame([], (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->getValue($bag));
    }

    public function testIsolatedTraversalKeepsSnapshotKeysAndLiveReferencedValues()
    {
        $first = new AttributeBoundaryValue(1);
        $later = new AttributeBoundaryValue(2);
        $replacement = new AttributeBoundaryValue(3);
        $data = ['first' => $first, 'later' => &$later];
        $bag = new AttributeBag('storage', true);
        $bag->initialize($data);
        $calls = [];
        AttributeBoundaryValue::$hook = static function ($value) use ($first, $replacement, &$later, &$data, &$calls) {
            $calls[] = [$value->number, in_array('symfony_rust_attribute_all', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
            if ($value === $first) {
                $later = $replacement;
                $data['added'] = 4;
            }
        };
        $all = $bag->all();
        self::assertSame(['first', 'later'], array_keys($all));
        self::assertSame(1, $all['first']->number);
        self::assertSame(3, $all['later']->number);
        self::assertSame([[1, extension_loaded('symfony_rust')], [3, extension_loaded('symfony_rust')]], $calls);
        self::assertSame(4, $data['added']);
    }

    public function testReplaceResetsStateBeforeVirtualSetAndStopsOnFailure()
    {
        $later = 'before';
        $bag = new class($later) extends AttributeBag {
            public array $calls = [];

            public function __construct(public string &$later)
            {
                parent::__construct();
            }

            public function set(string $name, mixed $value): void
            {
                $this->calls[] = [$name, $value, (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->getValue($this), (new ReflectionProperty(AttributeBag::class, 'payloads'))->getValue($this), in_array('symfony_rust_attribute_replace', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $this->later = 'after';
                parent::set($name, $value);
                if ('later' === $name) {
                    throw new RuntimeException('Set failed.');
                }
            }
        };
        $data = ['old' => true];
        $bag->initialize($data);
        (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($bag, ['old' => 1]);
        (new ReflectionProperty(AttributeBag::class, 'payloads'))->setValue($bag, ['old' => []]);
        try {
            $bag->replace([7 => 'first', 'later' => &$later, 'never' => true]);
            self::fail('Set must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Set failed.', $error->getMessage());
        }
        self::assertSame([['7', 'first', [], [], extension_loaded('symfony_rust')], ['later', 'after', [], [], extension_loaded('symfony_rust')]], $bag->calls);
        self::assertSame([7 => 'first', 'later' => 'after'], $data);
    }

    public function testClearMergesCachedValuesAndRetainsNumericKeysAndReferences()
    {
        $bag = new AttributeBag();
        $external = 'original';
        $data = [7 => &$external, 'item' => 'stored'];
        $bag->initialize($data);
        $cached = new stdClass();
        (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($bag, ['item' => $cached, 'stale' => null]);
        $all = $bag->clear();
        $external = 'changed';
        self::assertSame([7 => 'changed', 'item' => $cached, 'stale' => null], $all);
        self::assertSame([], $data);
        self::assertSame([], (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->getValue($bag));
    }

    public function testRemoveReleasesTheSelectedValueWhenDestructionClearsCachesAndThrows()
    {
        $bag = new AttributeBag();
        $data = ['item' => new class($bag) {
            public function __construct(public AttributeBag $bag)
            {
            }

            public function __destruct()
            {
                (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($this->bag, []);
                (new ReflectionProperty(AttributeBag::class, 'payloads'))->setValue($this->bag, []);
                throw new RuntimeException('Release failed.');
            }
        }];
        $bag->initialize($data);
        $selected = new stdClass();
        $weak = WeakReference::create($selected);
        (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($bag, ['item' => $selected]);
        unset($selected);
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $bag->remove('item');
                self::fail('Release must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Release failed.', $error->getMessage());
                self::assertSame([], $data);
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public function testDebugReadsReturnFreshStateAfterSerialization()
    {
        $object = new AttributeBoundaryValue(1);
        $data = ['item' => $object];
        $bag = new AttributeBag('storage', false, true);
        $bag->initialize($data);
        $calls = [];
        AttributeBoundaryValue::$hook = static function () use (&$data, &$calls) {
            $data['item'] = 'replacement';
            $calls[] = in_array('symfony_rust_attribute_get', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
        };
        self::assertSame('replacement', $bag->get('item'));
        self::assertSame([extension_loaded('symfony_rust')], $calls);
        self::assertArrayHasKey('item', (new ReflectionProperty(AttributeBag::class, 'payloads'))->getValue($bag));
    }

    public function testClearReleasesTheReturnArrayWhenCacheDestructionThrows()
    {
        $bag = new AttributeBag();
        $data = ['item' => new stdClass()];
        $weak = WeakReference::create($data['item']);
        $bag->initialize($data);
        (new ReflectionProperty(AttributeBag::class, 'payloads'))->setValue($bag, ['drop' => new class {
            public function __destruct()
            {
                throw new RuntimeException('Cache destruction failed.');
            }
        }]);
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $bag->clear();
                self::fail('Cache destruction must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Cache destruction failed.', $error->getMessage());
                self::assertSame([], $data);
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public function testIsolatedTraversalReleasesPartialOutputWhenALaterCloneClearsStateAndThrows()
    {
        $bag = new AttributeBag('storage', true);
        $data = ['first' => new AttributeBoundaryValue(1), 'second' => new AttributeBoundaryValue(2)];
        $bag->initialize($data);
        $weak = null;
        AttributeBoundaryValue::$hydrated = static function ($copy) use (&$weak) { $weak = WeakReference::create($copy); };
        AttributeBoundaryValue::$hook = static function ($source) use ($bag, &$data) {
            if (2 === $source->number) {
                $data = [];
                (new ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($bag, []);
                throw new RuntimeException('Later clone failed.');
            }
        };
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $bag->all();
                self::fail('The later clone must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Later clone failed.', $error->getMessage());
                self::assertSame([], $data);
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public function testReportPublishesBeforeDeprecationAndDoesNotRepeatAfterAThrow()
    {
        $object = new AttributeBoundaryValue(1);
        $data = ['item' => $object];
        $bag = new AttributeBag('storage', false, true);
        $bag->initialize($data);
        $bag->get('item');
        $object->number = 2;
        $before = (new ReflectionProperty(AttributeBag::class, 'payloads'))->getValue($bag);
        $calls = [];
        set_error_handler(static function ($level, $message) use ($bag, $before, &$calls): bool {
            if (\E_USER_DEPRECATED !== $level) {
                return false;
            }
            $calls[] = [$message, $before !== (new ReflectionProperty(AttributeBag::class, 'payloads'))->getValue($bag), in_array('symfony_rust_attribute_report', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
            throw new RuntimeException('Deprecation intercepted.');
        });
        try {
            try {
                $bag->reportChangesWithoutSet();
                self::fail('Deprecation must interrupt the call.');
            } catch (RuntimeException $error) {
                self::assertSame('Deprecation intercepted.', $error->getMessage());
            }
            $bag->reportChangesWithoutSet();
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $calls);
        self::assertSame('Since symfony/http-foundation 8.2: Saving changes made to the value of session attribute "item" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.', $calls[0][0]);
        self::assertSame([true, extension_loaded('symfony_rust')], array_slice($calls[0], 1));
    }
}

class AttributeBoundaryValue
{
    public static ?Closure $hook = null;
    public static ?Closure $hydrated = null;

    public function __construct(public int $number = 1)
    {
    }

    public function __serialize(): array
    {
        (self::$hook ?? static fn () => null)($this);

        return ['number' => $this->number];
    }

    public function __unserialize(array $data): void
    {
        $this->number = $data['number'];
        (self::$hydrated ?? static fn () => null)($this);
    }
}
