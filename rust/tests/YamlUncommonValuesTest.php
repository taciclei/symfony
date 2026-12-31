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
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

final class YamlUncommonValuesTest extends TestCase
{
    #[DataProvider('values')]
    public function testValuesAtTheEndOfALongDocument(string $text, mixed $expected, int $flags = 0)
    {
        $before = '';
        $values = [];
        for ($i = 0; $i < 12; ++$i) {
            $before .= "key$i: some text\n";
            $values["key$i"] = 'some text';
        }
        self::assertEquals($values + ['last' => $expected], Yaml::parse($before.$text, $flags));
        self::assertEquals(['last' => $expected], Yaml::parse($text, $flags));
    }

    public static function values(): iterable
    {
        yield 'literal' => ["last: |\n  a\n  b\n", "a\nb\n"];
        yield 'folded' => ["last: >-\n  a\n  b\n", 'a b'];
        yield 'literal in a sequence' => ["last:\n  - |\n    a\n", ["a\n"]];
        yield 'anchor' => ["last: [&x 1, *x]\n", [1, 1]];
        yield 'constant' => ["last: !php/const PHP_INT_SIZE\n", \PHP_INT_SIZE, Yaml::PARSE_CONSTANT];
        yield 'string tag' => ["last: !!str 12\n", '12'];
        yield 'custom tag' => ["last: !tag a\n", new TaggedValue('tag', 'a'), Yaml::PARSE_CUSTOM_TAGS];
        yield 'marks in quotes' => ["last: \"a: &x - *y: |\"\n", 'a: &x - *y: |'];
        yield 'marks in a comment' => ["last: a # b: *x\n# c: |\n", 'a'];
        yield 'marks in the text' => ["last: a & b * c > d | e\n", 'a & b * c > d | e'];
        yield 'mark after a dash' => ["last: a - & b\n", 'a - & b'];
    }

    public function testDocumentsWithoutData()
    {
        self::assertNull(Yaml::parse(''));
        self::assertNull(Yaml::parse("\n"));
        self::assertNull(Yaml::parse("# comment\n"));
    }
}
