<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class InputStringMethodsTest extends TestCase
{
    public function testBothArgumentsAreConvertedBeforeReadingTheMap()
    {
        $bag = new InputBag(['key' => 'initial']);
        $events = new ArrayObject();
        $argument = new class($bag, $events) implements Stringable {
            public function __construct(private InputBag $bag, private ArrayObject $events)
            {
            }

            public function __toString(): string
            {
                $this->events[] = $this->bag->get('key');
                $this->bag->set('key', count($this->events));

                return 'key';
            }
        };
        self::assertSame('2', $bag->getString(default: $argument, key: $argument));
        self::assertSame(['initial', 1], $events->getArrayCopy());
        self::assertSame(2, $bag->get('key'));
    }

    public function testFailedDefaultConversionOnAHitKeepsTheOriginalException()
    {
        $failure = new RuntimeException('Default conversion failed.');
        $default = new class($failure) implements Stringable {
            public function __construct(private RuntimeException $failure)
            {
            }

            public function __toString(): string
            {
                throw $this->failure;
            }
        };
        try {
            (new InputBag(['key' => 'stored']))->getString('key', $default);
            self::fail('An explicit default must be converted before the lookup.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testWeakCallsKeepCallerReferencesAndStoredNull()
    {
        $bag = new InputBag([1 => null, '01' => 'leading']);
        $method = new ReflectionMethod($bag, 'getString');
        $key = 1;
        $default = 123;
        $args = ['default' => &$default, 'key' => &$key];
        self::assertSame('', $method->invokeArgs($bag, $args));
        self::assertSame(1, $key);
        $key = 2;
        self::assertSame('123', $method->invokeArgs($bag, $args));
        self::assertSame(2, $key);
        self::assertSame(123, $default);
        self::assertSame('leading', $bag->getString('01', false, 'extra'));
        self::assertSame('', $bag->getString('missing'));
    }

    public function testNumericAndBinaryResultsFollowTheCurrentValue()
    {
        $item = 0;
        $bag = new InputBag(['key' => &$item]);
        foreach ([true, false, null, -0.0, \PHP_INT_MIN, \PHP_INT_MAX, \INF, 1.234567890123456, "a\0\xff"] as $item) {
            self::assertSame((string) $item, $bag->getString('key', 'default'));
        }
    }

    public function testNanWarningCanReplaceTheMapDuringConversion()
    {
        $bag = new InputBag(['key' => \NAN]);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings, $bag): bool {
            $warnings[] = [$level, $message];
            $bag->replace(['key' => 'updated']);

            return true;
        });
        try {
            $value = \NAN;
            $expected = (string) $value;
            $expectedWarnings = $warnings;
            $warnings = [];
            $bag->set('key', $value);
            self::assertSame($expected, $bag->getString('key'));
            self::assertSame($expectedWarnings, $warnings);
            self::assertSame((bool) $expectedWarnings, 'updated' === $bag->get('key'));
        } finally {
            restore_error_handler();
        }
    }
}
