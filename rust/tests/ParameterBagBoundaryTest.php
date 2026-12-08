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
use Symfony\Component\HttpFoundation\ParameterBag;

final class ParameterBagBoundaryTest extends TestCase
{
    #[DataProvider('lookups')]
    public function testLookupUsesTheSelectedBackend(string $method, array $arguments, mixed $expected, int $reads)
    {
        $bag = new class(['key' => [42]]) extends ParameterBag {
            public array $frames = [];
            protected array $parameters = ['key' => [42]] {
                get {
                    $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return $this->parameters;
                }
            }
        };
        self::assertSame($expected, $bag->$method(...$arguments));
        self::assertCount($reads, $bag->frames);
        foreach ($bag->frames as $frames) {
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_parameter_'.$method, $frames, true));
        }
    }

    public static function lookups(): iterable
    {
        yield ['get', ['key'], [42], 2];
        yield ['get', ['missing', 'default'], 'default', 1];
        yield ['all', ['key'], [42], 1];
        yield ['all', [], ['key' => [42]], 1];
        yield ['has', ['key'], true, 1];
        yield ['keys', [], ['key'], 1];
    }

    public function testNullNumericAndBinaryKeys()
    {
        $bag = new ParameterBag([0 => null, '01' => false, "a\0\xff" => [42]]);
        self::assertTrue($bag->has('0'));
        self::assertNull($bag->get('0', 'fallback'));
        self::assertSame([], $bag->all('0'));
        self::assertSame(['0', '01', "a\0\xff"], $bag->keys());
        self::assertSame([42], $bag->all("a\0\xff"));
        self::assertFalse($bag->get('01', 'fallback'));
    }

    public function testGetReadsThePropertyAgainAfterPresenceCheck()
    {
        $bag = new class extends ParameterBag {
            public int $reads = 0;
            protected array $parameters = [] {
                get => ['key' => ++$this->reads];
            }
        };
        self::assertSame(2, $bag->get('key'));
        self::assertSame(2, $bag->reads);
    }

    public function testSecondPropertyReadKeepsExceptionIdentity()
    {
        $exception = new RuntimeException('Second read failed.');
        $bag = new class($exception) extends ParameterBag {
            private int $reads = 0;
            protected array $parameters = [] {
                get {
                    if (++$this->reads > 1) {
                        throw $this->exception;
                    }

                    return ['key' => 1];
                }
            }

            public function __construct(private RuntimeException $exception)
            {
            }
        };
        try {
            $bag->get('key');
            self::fail('The second getter must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testAllCoalescesAnUninitializedProperty()
    {
        $bag = new class extends ParameterBag {
            public function __construct()
            {
                unset($this->parameters);
            }
        };
        self::assertSame([], $bag->all('missing'));
        $this->expectException(Error::class);
        $bag->all();
    }

    public function testAllKeepsTheBinaryKeyInItsException()
    {
        $key = "a\0\xff";
        $bag = new ParameterBag([$key => false]);
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage(sprintf('Unexpected value for parameter "%s": expecting "array", got "bool".', $key));
        $bag->all($key);
    }

    public function testWritesKeepTypedReferencesAndCopyOnWrite()
    {
        $owner = new class {
            public int $value = 1;
        };
        $bag = new ParameterBag(['key' => &$owner->value, 'plain' => 2]);
        $copy = clone $bag;
        $bag->set('key', 3);
        $bag->add(['plain' => 4]);
        self::assertSame(['key' => 3, 'plain' => 2], $copy->all());
        self::assertSame(['key' => 3, 'plain' => 4], $bag->all());
        $this->expectException(TypeError::class);
        $bag->set('key', new stdClass());
    }

    #[DataProvider('conversions')]
    public function testConversionsKeepVirtualLookup(string $method, array $arguments, mixed $value, mixed $expected, ?string $native)
    {
        $bag = new class($value) extends ParameterBag {
            public array $frames = [];

            public function __construct(private mixed $value)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->value;
            }
        };
        self::assertSame($expected, $bag->$method(...$arguments));
        if (null !== $native) {
            self::assertSame(extension_loaded('symfony_rust'), in_array($native, $bag->frames, true));
        }
    }

    public static function conversions(): iterable
    {
        yield ['getString', ['key'], 42, '42', 'symfony_rust_parameter_string'];
        yield ['getAlpha', ['key'], 'a_12B', 'aB', 'symfony_rust_parameter_characters'];
        yield ['getAlnum', ['key'], 'a_12B', 'a12B', 'symfony_rust_parameter_characters'];
        yield ['getDigits', ['key'], 'a_12B', '12', 'symfony_rust_parameter_characters'];
        yield ['getEnum', ['key', ParameterBoundaryEnum::class], 'value', ParameterBoundaryEnum::Value, null];
        yield ['getEnum', ['key', ParameterBoundaryEnum::class, ParameterBoundaryEnum::Value], null, ParameterBoundaryEnum::Value, null];
    }

    public function testStringableFailuresPreserveIdentity()
    {
        $exception = new RuntimeException('String conversion failed.');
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
            (new ParameterBag(['key' => $value]))->getString('key');
            self::fail('The string conversion must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testInvalidEnumFactoryReturnKeepsTheMethodReturnError()
    {
        $factory = new class {
            public static function from($value): stdClass
            {
                return new stdClass();
            }
        };
        try {
            (new ParameterBag(['key' => 1]))->getEnum('key', $factory::class);
            self::fail('The invalid factory result must throw.');
        } catch (UnexpectedValueException $error) {
            self::assertInstanceOf(TypeError::class, $error->getPrevious());
            self::assertSame('Symfony\\Component\\HttpFoundation\\ParameterBag::getEnum(): Return value must be of type ?BackedEnum, stdClass returned', $error->getPrevious()->getMessage());
        }
    }

    public function testInvalidEnumRetainsItsPreviousException()
    {
        try {
            (new ParameterBag(['key' => 'invalid']))->getEnum('key', ParameterBoundaryEnum::class);
            self::fail('The enum conversion must throw.');
        } catch (UnexpectedValueException $error) {
            self::assertInstanceOf(ValueError::class, $error->getPrevious());
            self::assertSame('Parameter "key" cannot be converted to enum: '.$error->getPrevious()->getMessage().'.', $error->getMessage());
        }
    }

    #[DataProvider('filters')]
    public function testTypedConversionsAndCallbackOptionsKeepVirtualFilter(string $method, array $arguments, mixed $result, array $expected)
    {
        $bag = new class($result) extends ParameterBag {
            public array $call;
            public array $frames;

            public function __construct(private mixed $result)
            {
            }

            public function filter(string $key, mixed $default = null, int $filter = \FILTER_DEFAULT, mixed $options = []): mixed
            {
                $this->call = [$key, $default, $filter, $options];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->result;
            }
        };
        self::assertSame($result, $bag->$method(...$arguments));
        self::assertSame($expected, $bag->call);
        $native = 'filterCallback' === $method ? 'symfony_rust_parameter_callback' : 'symfony_rust_parameter_convert';
        self::assertSame(extension_loaded('symfony_rust'), in_array($native, $bag->frames, true));
    }

    public static function filters(): iterable
    {
        $flags = \FILTER_REQUIRE_SCALAR | \FILTER_NULL_ON_FAILURE;
        yield ['getInt', ['key', 5], 42, ['key', 5, \FILTER_VALIDATE_INT, ['flags' => $flags]]];
        yield ['getBoolean', ['key', true], false, ['key', true, \FILTER_VALIDATE_BOOL, ['flags' => $flags]]];
        $callback = static fn ($value) => $value;
        yield ['filterCallback', ['key', $callback], ['result'], ['key', null, \FILTER_CALLBACK, ['options' => $callback]]];
        yield ['filterCallback', ['key', $callback, 42, \FILTER_REQUIRE_ARRAY], ['result'], ['key', 42, \FILTER_CALLBACK, ['options' => $callback, 'flags' => \FILTER_REQUIRE_ARRAY]]];
    }
}

enum ParameterBoundaryEnum: string
{
    case Value = 'value';
}
