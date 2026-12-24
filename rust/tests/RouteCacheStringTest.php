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
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;

final class RouteCacheStringTest extends TestCase
{
    public static function lengths(): iterable
    {
        foreach ([0, 1, 62, 63, 64, 65, 66, 126, 127, 128, 129, 191, 192, 193, 255, 256, 257, 1024, 4095, 4096] as $length) {
            yield 'length '.$length => [$length];
        }
    }

    #[DataProvider('lengths')]
    public function testBlockBoundaries(int $length)
    {
        $prefix = str_repeat('r', $length);
        foreach (['', "'", '\\', "\0", "\n", "\r", "\xff", 'é', "\0'\\\n", str_repeat('x', 64)] as $middle) {
            $value = $prefix.$middle.str_repeat('s', 131);
            $expected = self::literal($value);
            self::assertSame($expected, CompiledUrlMatcherDumper::export($value));
            self::assertSame('['.$expected.' => ['.$expected.']]', CompiledUrlMatcherDumper::export([$value => [$value]]));
            self::assertSame(self::literal($prefix.$middle), CompiledUrlMatcherDumper::export($prefix.$middle));
        }
    }

    public function testEveryByteInsideLongValues()
    {
        $all = implode('', array_map(chr(...), range(0, 255)));
        foreach ([0, 1, 31, 32, 63, 64, 65] as $offset) {
            $value = str_repeat('a', $offset).$all.str_repeat("\n'\\\0", 32).str_repeat('z', 192).$all;
            self::assertSame(self::literal($value), CompiledUrlMatcherDumper::export($value));
        }
    }

    public function testExpansionAndFallback()
    {
        foreach ([str_repeat('x', (1 << 20) - 2), str_repeat('y', 1 << 20), str_repeat("\0", 100000)] as $value) {
            self::assertSame(self::literal($value), CompiledUrlMatcherDumper::export($value));
            self::assertSame("'next'", CompiledUrlMatcherDumper::export('next'));
        }
    }

    private static function literal(string $value): string
    {
        return str_replace("\n", '\'."\n".\'', var_export($value, true));
    }
}
