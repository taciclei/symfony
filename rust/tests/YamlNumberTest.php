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
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class YamlNumberTest extends TestCase
{
    #[DataProvider('scalars')]
    public function testScalarsThatLookLikeNumbers(string $source, mixed $expected)
    {
        self::assertSame(['a' => $expected, 'b' => 1], Yaml::parse("a: $source\nb: 1"));
        self::assertSame([[$expected, 'x'], $expected], Yaml::parse("- [$source, x]\n- $source # comment"));
        self::assertSame(['a' => ['b' => $expected]], Yaml::parse("a: { b: $source }"));
    }

    public static function scalars(): iterable
    {
        foreach ([
            '1e3' => 1000.0, '-1.5E-3' => -0.0015, '+.5' => 0.5, '1.' => 1.0, '1e999' => \INF, '5e' => '5e',
            '+12' => 12, '1_000' => 1000, '-1_0' => -10, '0644' => '0644', '-0' => '-0', '0_7' => '07', '+007' => '007',
            '0o644' => 420, '-0o17' => -15, '+0o1_7' => 15, '0o8' => '0o8', '0O17' => '0O17', '0o' => '0o',
            '0x1F' => 31, '0xff_ff' => 65535, '-0x1F' => '-0x1F', '0X1F' => '0X1F', '0x7FFFFFFFFFFFFFFF' => \PHP_INT_MAX,
            '0o7777777777777777777777' => 73786976294838206463.0, '9223372036854775807' => \PHP_INT_MAX, '9223372036854775808' => '9223372036854775808',
            '.inf' => \INF, '-.INF' => -\INF, '+.inf' => '+.inf', 'inf' => 'inf', '+inf' => '+inf',
            '1.2.3' => '1.2.3', '127.0.0.1' => '127.0.0.1', '12:30' => '12:30', '1_0.5' => 10.5, '1._' => 1.0, '.' => '.', '+' => '+', '1-2' => '1-2',
            '2020-01-01' => 1577836800, '2020-1' => '2020-1', '2020-01-01T10:00:00Z' => 1577872800,
        ] as $source => $expected) {
            yield 'text '.$source => [(string) $source, $expected];
        }
    }

    public function testNotANumber()
    {
        self::assertNan(Yaml::parse('a: .NaN')['a']);
        self::assertNan(Yaml::parse('[.nan]')[0]);
    }

    public function testKeysAreEvaluatedToo()
    {
        self::assertSame([15 => 1, 1000 => 2, '-010' => 3, 12 => 4, '1.2.3' => 5, '0644' => 6], Yaml::parse("0xf: 1\n1_000: 2\n-01_0: 3\n+12: 4\n1.2.3: 5\n0644: 6"));
    }

    public function testAColonBeforeAHashIsMalformedInAFlowCollection()
    {
        self::assertSame(['a' => '1:#2'], Yaml::parse('a: 1:#2'));
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string at line 1 (near "a: [1:#2, b]").');
        Yaml::parse('a: [1:#2, b]');
    }
}
