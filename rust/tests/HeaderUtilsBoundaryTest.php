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
use Symfony\Component\HttpFoundation\HeaderUtils;

final class HeaderUtilsBoundaryTest extends TestCase
{
    public function testCombineKeepsArrayAccessOrderNullDefaultAndNativeTraversal()
    {
        $calls = [];
        $part = new class($calls) implements ArrayAccess {
            public function __construct(public array &$calls)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                $this->calls[] = ['exists', $offset];

                return true;
            }

            public function offsetGet(mixed $offset): mixed
            {
                $this->calls[] = ['get', $offset, in_array('symfony_rust_header_utils_combine', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return 0 === $offset ? new class($this->calls) implements Stringable {
                    public function __construct(public array &$calls)
                    {
                    }

                    public function __toString(): string
                    {
                        $this->calls[] = ['string'];

                        return "A\0\xff";
                    }
                } : null;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                throw new LogicException('No writes.');
            }

            public function offsetUnset(mixed $offset): void
            {
                throw new LogicException('No writes.');
            }
        };
        self::assertSame(["a\0\xff" => true, '0' => 'last'], HeaderUtils::combine([$part, ['0', 'first'], ['0', 'last']]));
        self::assertSame([['get', 0, extension_loaded('symfony_rust')], ['string'], ['exists', 1], ['get', 1, extension_loaded('symfony_rust')]], $calls);
    }

    public function testCombineReleasesFreshValuesAfterALaterConversionFails()
    {
        $weak = null;
        $part = new class($weak) implements ArrayAccess {
            public function __construct(public ?WeakReference &$weak)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                return true;
            }

            public function offsetGet(mixed $offset): mixed
            {
                if (0 === $offset) {
                    return 'key';
                }
                $value = new stdClass();
                $this->weak = WeakReference::create($value);

                return $value;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                HeaderUtils::combine([$part, [[]]]);
                self::fail('Name conversion must fail.');
            } catch (TypeError $error) {
                self::assertStringStartsWith('strtolower(): Argument #1', $error->getMessage());
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public function testRenderingKeepsStrictTrueAndLiveReferencedValues()
    {
        $later = 'old';
        $frames = [];
        $first = new class($later, $frames) implements Stringable {
            public function __construct(public string &$later, public array &$frames)
            {
            }

            public function __toString(): string
            {
                $this->later = 'new value';
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'first';
            }
        };
        $input = ['a' => $first, 'b' => &$later, 2 => true, "x\0\xff" => false, 'zero' => 0];
        self::assertSame("a=first|| b=\"new value\"|| 2|| x\0\xff=\"\"|| zero=0", HeaderUtils::toString($input, '||'));
        self::assertSame('new value', $later);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_utils_render', $frames, true));
    }

    public function testRenderingDropsThePreviousItemBeforeConvertingTheNext()
    {
        $calls = [];
        $first = new class($first, $calls) implements Stringable {
            public function __construct(public mixed &$slot, public array &$calls)
            {
            }

            public function __toString(): string
            {
                $this->calls[] = 'first';
                $this->slot = null;

                return 'first';
            }

            public function __destruct()
            {
                $this->calls[] = 'release';
                throw new RuntimeException('Release failed.');
            }
        };
        $second = new class($calls) implements Stringable {
            public function __construct(public array &$calls)
            {
            }

            public function __toString(): string
            {
                $this->calls[] = 'second';

                return 'second';
            }
        };
        try {
            HeaderUtils::toString(['a' => &$first, 'b' => $second], ',');
            self::fail('Destruction must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Release failed.', $error->getMessage());
        }
        self::assertSame(['first', 'release'], $calls);
    }

    #[DataProvider('provideQuotes')]
    public function testQuoteKeepsBytesAndOriginalEndAnchor(string $value, string $expected)
    {
        self::assertSame($expected, HeaderUtils::quote($value));
    }

    public static function provideQuotes(): array
    {
        return [['', '""'], ['0', '0'], ["token\n", "token\n"], ["a\0\xff", "\"a\0\xff\""], ['a"b\\c', '"a\\"b\\\\c"']];
    }

    #[DataProvider('provideGroups')]
    public function testSplitKeepsRepeatedSeparatorsAndFalseyTail(string $header, string $separators, array $expected)
    {
        self::assertSame($expected, HeaderUtils::split($header, $separators));
    }

    public static function provideGroups(): array
    {
        return [['x=""', ',=', [['x', '']]], ['a="x"=y', ',=', [['a', 'x=y']]], ['x=0foo', '=0', ['x', '0']], ['a0b', ',0', ['a']], ['a,b', ',,', [['a'], ['b']]], ["a\0b,c\xff", ',', ["a\0b", "c\xff"]], ['a=b=c', ',;=', [[['a', 'b=c']]]]];
    }

    public function testEmptyQuotedPartKeepsWarningAndNativeGroupPolicy()
    {
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = [$level, $message, in_array('symfony_rust_header_utils_group', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

            return true;
        });
        try {
            self::assertSame([['']], HeaderUtils::split('""', ','));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Uninitialized string offset 0', extension_loaded('symfony_rust')]], $warnings);
    }

    public function testEmptySeparatorFailsBeforeMatching()
    {
        try {
            HeaderUtils::split('x', '');
            self::fail('A separator is required.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('At least one separator must be specified.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_utils_split', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testDeepGroupingPreservesEveryLevel()
    {
        $group = HeaderUtils::split('value', str_repeat(';', 512));
        for ($i = 0; $i < 512; ++$i) {
            $group = $group[0];
        }
        self::assertSame('value', $group);
    }

    public function testConfiguredPcreLimitsKeepSelectionAndErrorState()
    {
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            self::assertSame('"token"', HeaderUtils::quote('token'));
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            self::assertSame([], HeaderUtils::split('a,b', ','));
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            try {
                HeaderUtils::unquote('"token"');
                self::fail('The codec must fail.');
            } catch (TypeError $error) {
                self::assertStringContainsString('HeaderUtils::unquote(): Return value must be of type string, null returned', $error->getMessage());
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    #[DataProvider('provideInvalidDisposition')]
    public function testDispositionValidationOrderAndNativePolicy(string $disposition, string $filename, string $fallback, string $message)
    {
        try {
            HeaderUtils::makeDisposition($disposition, $filename, $fallback);
            self::fail('Disposition must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_utils_disposition', array_column($error->getTrace(), 'function'), true));
        }
    }

    public static function provideInvalidDisposition(): array
    {
        return [
            ['INLINE', '/bad', "\xff%/", 'The disposition must be either "attachment" or "inline".'],
            ['inline', '/bad', "\xff%/", 'The filename fallback must only contain ASCII characters.'],
            ['inline', '/bad', '%/', 'The filename fallback cannot contain the "%" character.'],
            ['inline', '/bad', 'safe', 'The filename and the fallback cannot contain the "/" and "\\" characters.'],
        ];
    }

    public function testDispositionKeepsStrictFallbackAndBinaryUrlEncoding()
    {
        self::assertSame("inline; filename=0; filename*=utf-8''x%00%FF", HeaderUtils::makeDisposition('inline', "x\0\xff", '0'));
        self::assertSame('attachment; filename=""', HeaderUtils::makeDisposition('attachment', ''));
    }

    public function testInternalCallsKeepSelfScope()
    {
        $class = new class extends HeaderUtils {
            public function __construct()
            {
            }

            public static function quote(string $s): string
            {
                throw new LogicException('Override must not run.');
            }

            public static function unquote(string $s): string
            {
                throw new LogicException('Override must not run.');
            }

            public static function toString(array $assoc, string $separator): string
            {
                throw new LogicException('Override must not run.');
            }
        };
        self::assertSame(['x'], $class::split('"x"', ','));
        self::assertSame('inline; filename="x y"', $class::makeDisposition('inline', 'x y'));
    }
}
