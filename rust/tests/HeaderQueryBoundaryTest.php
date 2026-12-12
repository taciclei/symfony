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

final class HeaderQueryBoundaryTest extends TestCase
{
    #[DataProvider('provideQueries')]
    public function testQueryKeepsBinaryNamesReferencesAndZendKeyRules(string $query, bool $ignore, string $separator, array $expected)
    {
        self::assertSame($expected, HeaderUtils::parseQuery($query, $ignore, $separator));
    }

    public static function provideQueries(): array
    {
        return [
            ['a=1||a=2||=z||b%00c=v', true, '||', ['a' => ['1', '2'], '' => ['z'], 'b' => ['v']]],
            ['a[]=1&a[2]=2&a[]=3', false, '&', ['a' => [0 => '1', 2 => '2', 3 => '3']]],
            ['00=x&0=y&-1=z&a.b=v', false, '&', ['00' => 'x', 0 => 'y', -1 => 'z', 'a.b' => 'v']],
            ['a[b c=x', false, '&', ['a[b_c' => 'x']],
            ['x=1&x[y]=2&x=3', false, '&', ['x' => '3']],
            ['a=1%00two&a%00b=c', false, '&', ['a' => 'c']],
            ["\ta=1&+a=2&%20a=3", false, '&', ["\ta" => '1', 'a' => '3']],
            ['&', true, '&', ['' => ['', '']]],
            ["a=one&two\0b=x", false, "\0", ['a' => 'one&two', 'b' => 'x']],
            ['%FF.a=%00%FF', false, '&', ["\xff.a" => "\0\xff"]],
            ['a[b]=1;a[b]=2', true, ';', ['a[b]' => ['1', '2']]],
        ];
    }

    public function testEmptySeparatorKeepsEngineExceptionAndNativePath()
    {
        try {
            HeaderUtils::parseQuery('a=b', false, '');
            self::fail('The separator must fail.');
        } catch (ValueError $error) {
            self::assertSame('explode(): Argument #1 ($separator) must not be empty', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_utils_query', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testNestingLimitKeepsSuppressedWarningAndRemainingKeys()
    {
        $query = 'key'.str_repeat('[part]', (int) ini_get('max_input_nesting_level') + 1).'=bad&ok=value';
        $seen = [];
        $display = ini_set('display_errors', '0');
        $reporting = error_reporting(-1);
        set_error_handler(static function ($level, $message) use (&$seen) {
            $seen[] = [$level, (bool) (error_reporting() & $level), in_array('symfony_rust_header_utils_query', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

            return true;
        });
        try {
            self::assertSame(['ok' => 'value'], HeaderUtils::parseQuery($query));
        } finally {
            restore_error_handler();
            error_reporting($reporting);
            ini_set('display_errors', $display);
        }
        self::assertSame([[\E_WARNING, false, extension_loaded('symfony_rust')]], $seen);
    }
}
