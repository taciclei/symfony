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

final class YamlFlowKeyTest extends TestCase
{
    #[DataProvider('provideRejectedKeys')]
    public function testAPlainFlowKeyEndsAtItsFirstColon(string $document, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        Yaml::parse($document);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideRejectedKeys(): iterable
    {
        $colon = 'Colons must be followed by a space';
        yield 'text' => ['a: {b:c: 1}', $colon];
        yield 'time' => ['{12:30:45: 90}', $colon];
        yield 'two colons' => ['- [{a:: 1}, 22]', $colon];
        yield 'number before the colon' => ['a: {1.:: b}', 'Implicit casting of incompatible mapping keys'];
        yield 'special float as the value' => ['{a:b: .inf}', $colon];
    }

    public function testOtherKeysKeepTheirColons()
    {
        self::assertSame(['12:30:45' => 90, 'a' => ['b:c' => 1, 'd' => 'e:f']], Yaml::parse("12:30:45: 90\na: {\"b:c\": 1, d: e:f}"));
    }
}
