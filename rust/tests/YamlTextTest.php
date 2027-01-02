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
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * Blocks of text, escape sequences and keys with spaces.
 */
final class YamlTextTest extends TestCase
{
    #[DataProvider('documents')]
    public function testDocument(string $yaml, mixed $expected)
    {
        self::assertEquals($expected, Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function documents(): iterable
    {
        yield 'literal' => ["a: |\n  one\n    two\n\n  # three\nb: 1\n", ['a' => "one\n  two\n\n# three\n", 'b' => 1]];
        yield 'folded' => ["a: >\n  one\n  two\n\n  three\n    four\n  five\n", ['a' => "one two\nthree\n  four\nfive\n"]];
        yield 'strip' => ["a: |-\n  one\n\n\nb: >-\n  two\n\n", ['a' => 'one', 'b' => 'two']];
        yield 'keep' => ["a: |+\n  one\n\n\nb: >+\n  two\n\n", ['a' => "one\n\n\n", 'b' => "two\n\n"]];
        yield 'end of the document' => ["a: |\n  one", ['a' => 'one']];
        yield 'header only' => ['a: |', ['a' => '']];
        yield 'empty' => ["a: |\nb: |+\n\n\nc: 1", ['a' => '', 'b' => "\n\n", 'c' => 1]];
        yield 'comment on the header' => ["a: | # comment\n  one\n", ['a' => "one\n"]];
        yield 'indentation on the header' => ["a: |2\n    one\n", ['a' => "  one\n"]];
        yield 'nested' => ["a:\n  - |\n    one\n  - b: >\n      two\n    c: 3\n", ['a' => ["one\n", ['b' => "two\n", 'c' => 3]]]];
        yield 'markers in the text' => ["a: |\n  ---\n  - &b *c\n", ['a' => "---\n- &b *c\n"]];
        yield 'escape sequences' => ['a: "\x41\u00e9\U0001F600\t\e\0\/\N\_"', ['a' => "Aé😀\t\e\0/\u{85}\u{a0}"]];
        yield 'doubled quotes' => ["a: 'it''s'\nb: ''''\nc: ['''x', '']", ['a' => "it's", 'b' => "'", 'c' => ["'x", '']]];
        yield 'named services' => ["App\\Clock \$clock: '@clock'\niterable \$all : 1\na[b]: 2\na:b: 3", ['App\Clock $clock' => '@clock', 'iterable $all' => 1, 'a[b]' => 2, 'a:b' => 3]];
        yield 'text of a tag' => ["a: [!env '%env(A)%', !service '@b']", ['a' => [new TaggedValue('env', '%env(A)%'), new TaggedValue('service', '@b')]]];
    }

    #[DataProvider('errors')]
    public function testError(string $yaml)
    {
        $this->expectException(ParseException::class);
        Yaml::parse($yaml);
    }

    public static function errors(): iterable
    {
        yield 'less indented text' => ["a: |\n    one\n  two\n"];
        yield 'colon in the comment of an item' => ["- | # b: c\n  one\n"];
        yield 'unknown header' => ["a: |x\n  one\n"];
        yield 'unknown escape sequence' => ['a: "\z"'];
        yield 'duplicate key' => ["a b: 1\na b: 2"];
        yield 'comment before the colon' => ["a: 1\na #b: 1"];
    }
}
