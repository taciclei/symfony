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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\UnexpectedValueException;
use Symfony\Component\HttpFoundation\InputBag;

final class InputBagBoundaryTest extends TestCase
{
    public function testInvalidDefaultIsRejectedBeforeReadingTheStoredValue()
    {
        $bag = new InputBag(['key' => []]);
        try {
            $bag->get('key', []);
            self::fail('The default must be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Expected a scalar value as a 2nd argument to "Symfony\\Component\\HttpFoundation\\InputBag::get()", "array" given.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_get', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testNonScalarStoredValueUsesTheSelectedBackend()
    {
        try {
            (new InputBag(['key' => []]))->get('key');
            self::fail('The array must be rejected.');
        } catch (BadRequestException $error) {
            self::assertSame('Input value "key" contains a non-scalar value.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_get', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testNullAndSelfSentinelKeepTheirDifferentMeanings()
    {
        $sentinel = null;
        $bag = new InputBag(['self' => &$sentinel, 'null' => null, 0 => false, "a\0\xff" => 'value']);
        $sentinel = $bag;
        self::assertSame('default', $bag->get('self', 'default'));
        self::assertNull($bag->get('null', 'default'));
        self::assertFalse($bag->get('0', 'default'));
        self::assertSame('value', $bag->get("a\0\xff"));
    }

    public function testStringableDefaultKeepsReturnTypeErrorAndPreviousException()
    {
        $exception = new RuntimeException('Input conversion failed.');
        $value = new class($exception) implements Stringable {
            public function __construct(private RuntimeException $exception)
            {
            }

            public function __toString(): string
            {
                throw $this->exception;
            }
        };
        try {
            (new InputBag())->get('missing', $value);
            self::fail('The conversion must throw.');
        } catch (TypeError $caught) {
            self::assertSame($exception, $caught->getPrevious());
            self::assertStringStartsWith('Symfony\\Component\\HttpFoundation\\InputBag::get(): Return value must be of type string|int|float|bool|null, ', $caught->getMessage());
        }
    }

    #[DataProvider('bulkMethods')]
    public function testBulkWritesKeepTheirPartialStateOnFailure(string $method, array $expected)
    {
        $bag = new InputBag(['old' => 'kept']);
        try {
            $bag->$method(['first' => 'written', 'invalid' => new stdClass(), 'last' => 'unreached']);
            self::fail('The invalid input must throw.');
        } catch (InvalidArgumentException $error) {
            self::assertSame($expected, $bag->all());
            self::assertSame('Expected a scalar, or an array as a 2nd argument to "Symfony\\Component\\HttpFoundation\\InputBag::set()", "stdClass" given.', $error->getMessage());
            $frames = array_column($error->getTrace(), 'function');
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_'.$method, $frames, true));
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_set', $frames, true));
        }
    }

    public static function bulkMethods(): iterable
    {
        yield ['add', ['old' => 'kept', 'first' => 'written']];
        yield ['replace', ['first' => 'written']];
    }

    public function testBulkKeysKeepNumericCoercionAndBinaryStrings()
    {
        $shared = 'original';
        $inputs = [42 => 'integer', '042' => 'string', "a\0\xff" => &$shared];
        $bag = new InputBag();
        $bag->add($inputs);
        $shared = 'changed';
        self::assertSame([42 => 'integer', '042' => 'string', "a\0\xff" => 'original'], $bag->all());
    }

    public function testSetKeepsTypedReferenceAssignmentAndPriorBulkWrites()
    {
        $owner = new class {
            public int $value = 1;
        };
        $bag = new InputBag(['key' => &$owner->value]);
        try {
            $bag->add(['first' => 'written', 'key' => 'invalid', 'last' => 'unreached']);
            self::fail('The typed reference must reject the value.');
        } catch (TypeError) {
            self::assertSame(1, $owner->value);
            self::assertSame(['key' => 1, 'first' => 'written'], $bag->all());
        }
    }

    public function testReplacePublishesItsResetBeforeDestructorReentry()
    {
        $bag = null;
        $frames = [];
        $bag = new InputBag(['old' => new class($bag, $frames) {
            public function __construct(private mixed &$bag, private array &$frames)
            {
            }

            public function __destruct()
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->bag->set('reentry', 'visible');
            }
        }]);
        $bag->replace(['new' => 'written']);
        self::assertSame(['reentry' => 'visible', 'new' => 'written'], $bag->all());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_replace', $frames, true));
    }

    public function testBulkIterationReadsSharedValuesAfterDestructorMutation()
    {
        $shared = 'old';
        $bag = new InputBag(['first' => new class($shared) {
            public function __construct(private mixed &$shared)
            {
            }

            public function __destruct()
            {
                $this->shared = 'changed';
            }
        }]);
        $bag->add(['first' => 'replacement', 'second' => &$shared]);
        self::assertSame(['first' => 'replacement', 'second' => 'changed'], $bag->all());
    }

    public function testThrowingDestructorStopsBulkWritesAfterPublishingTheValue()
    {
        $exception = new RuntimeException('Input destructor failed.');
        $bag = new InputBag(['first' => new class($exception) {
            public function __construct(private RuntimeException $exception)
            {
            }

            public function __destruct()
            {
                throw $this->exception;
            }
        }]);
        try {
            $bag->add(['first' => 'replacement', 'second' => 'unreached']);
            self::fail('The destructor must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
            self::assertSame(['first' => 'replacement'], $bag->all());
        }
    }

    public function testStoredCyclesRemainVisibleToTheGarbageCollector()
    {
        $bag = new InputBag();
        $bag->add(['cycle' => [$bag]]);
        $reference = WeakReference::create($bag);
        unset($bag);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testEmptyAddDoesNotInitializeAnUnsetProperty()
    {
        $bag = new InputBag();
        Closure::bind(static function (InputBag $bag) { unset($bag->parameters); }, null, InputBag::class)($bag);
        $bag->add([]);
        $property = new ReflectionProperty(InputBag::class, 'parameters');
        self::assertFalse($property->isInitialized($bag));
        $bag->replace([]);
        self::assertSame([], $bag->all());
    }

    #[DataProvider('conversions')]
    public function testConversionsUseNativePolicyAndKeepStringableValues(string $method, string $text, mixed $expected, string $native)
    {
        $frames = [];
        $value = new class($text, $frames) implements Stringable {
            public function __construct(private string $text, private array &$frames)
            {
            }

            public function __toString(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->text;
            }
        };
        self::assertSame($expected, (new InputBag(['key' => $value]))->$method('key'));
        self::assertSame(extension_loaded('symfony_rust'), in_array($native, $frames, true));
    }

    public static function conversions(): iterable
    {
        yield ['getString', 'value', 'value', 'symfony_rust_input_string'];
        yield ['getInt', '42', 42, 'symfony_rust_parameter_convert'];
        yield ['getBoolean', 'true', true, 'symfony_rust_parameter_convert'];
    }

    public function testNestedFilterKeepsKeysAndNativeCallbackExecution()
    {
        $frames = [];
        $bag = new InputBag(['key' => [42 => ['01' => 'a'], "a\0\xff" => 'b']]);
        $result = $bag->filterCallback('key', static function ($value) use (&$frames) {
            $frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

            return strtoupper($value);
        }, null, \FILTER_REQUIRE_ARRAY);
        self::assertSame([42 => ['01' => 'A'], "a\0\xff" => 'B'], $result);
        self::assertCount(2, $frames);
        foreach ($frames as $stack) {
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_filter', $stack, true));
        }
    }

    public function testArrayFlagCheckPrecedesCallbackValidation()
    {
        $flags = 0;
        try {
            (new InputBag(['key' => []]))->filter('key', null, \FILTER_CALLBACK, ['flags' => &$flags, 'options' => 'strtoupper']);
            self::fail('The array flag must be required.');
        } catch (BadRequestException $error) {
            self::assertSame('Input value "key" contains an array, but "FILTER_REQUIRE_ARRAY" or "FILTER_FORCE_ARRAY" flags were not set.', $error->getMessage());
            self::assertSame(0, $flags);
        }
    }

    public function testInvalidCallbackDoesNotMutateFlags()
    {
        $flags = 0;
        try {
            (new InputBag(['key' => 'a']))->filter('key', null, \FILTER_CALLBACK, ['flags' => &$flags, 'options' => 'strtoupper']);
            self::fail('The callback must be a closure.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('A Closure must be passed to "Symfony\\Component\\HttpFoundation\\InputBag::filter()" when FILTER_CALLBACK is used, "string" given.', $error->getMessage());
            self::assertSame(0, $flags);
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_input_filter', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testFilteringUsesTheRawValueAndArrayDefault()
    {
        $bag = new InputBag(['object' => new stdClass()]);
        self::assertNull($bag->filter('object', null, \FILTER_DEFAULT, \FILTER_NULL_ON_FAILURE));
        self::assertSame([42], $bag->filter('missing', ['42'], \FILTER_VALIDATE_INT, \FILTER_REQUIRE_ARRAY));
    }

    public function testFilteringCopiesAReferencedRootBeforeCallbackMutation()
    {
        $source = ['a'];
        $bag = new InputBag(['key' => &$source]);
        $result = $bag->filterCallback('key', static function ($value) use (&$source) {
            $source = ['changed'];

            return strtoupper($value);
        }, null, \FILTER_REQUIRE_ARRAY);
        self::assertSame(['A'], $result);
        self::assertSame(['changed'], $source);
    }

    public function testTypedFlagReferencesKeepTheirCoercion()
    {
        $owner = new class {
            public string $flags;
        };
        $owner->flags = (string) \FILTER_REQUIRE_ARRAY;
        $result = (new InputBag(['key' => ['42']]))->filter('key', null, \FILTER_VALIDATE_INT, ['flags' => &$owner->flags]);
        self::assertSame([42], $result);
        self::assertSame((string) \FILTER_NULL_ON_FAILURE, $owner->flags);
    }

    public function testNestedFilterFailuresKeepIdentityAndPartialReferences()
    {
        $shared = 'a';
        $exception = new RuntimeException('Input filter failed.');
        $bag = new InputBag(['key' => ['first' => &$shared, ['fail']]]);
        try {
            $bag->filterCallback('key', static function ($value) use ($exception) {
                if ('fail' === $value) {
                    throw $exception;
                }

                return strtoupper($value);
            }, null, \FILTER_REQUIRE_ARRAY);
            self::fail('The nested callback must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
            self::assertSame('A', $shared);
        }
    }

    public function testInvalidEnumFactoryKeepsBothPreviousExceptions()
    {
        $factory = new class {
            public static function from($value): stdClass
            {
                return new stdClass();
            }
        };
        try {
            (new InputBag(['key' => 1]))->getEnum('key', $factory::class);
            self::fail('The enum factory result must be rejected.');
        } catch (BadRequestException $error) {
            self::assertInstanceOf(UnexpectedValueException::class, $error->getPrevious());
            self::assertInstanceOf(TypeError::class, $error->getPrevious()->getPrevious());
            self::assertSame($error->getPrevious()->getMessage(), $error->getMessage());
        }
    }
}
