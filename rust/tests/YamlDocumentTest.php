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
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

final class YamlDocumentTest extends TestCase
{
    #[DataProvider('documents')]
    public function testParsesDocuments(string $yaml, mixed $expected, int $flags = 0)
    {
        self::assertSame($expected, Yaml::parse($yaml, $flags));
    }

    public static function documents(): iterable
    {
        yield 'services' => [
            <<<'YAML'
                # comment
                services:
                    _defaults: { autowire: true, public: false } # comment

                    App\:
                        resource: '../src/'
                        exclude: ['../src/{Entity,Kernel.php}', "a\\b"]
                    App\Foo:
                        arguments: ['@bar', 1, 1.5, ~, null]
                        tags:
                        - { name: a.b, priority: -5 }
                        - name: c
                          event: d
                YAML,
            ['services' => [
                '_defaults' => ['autowire' => true, 'public' => false],
                'App\\' => ['resource' => '../src/', 'exclude' => ['../src/{Entity,Kernel.php}', 'a\b']],
                'App\Foo' => ['arguments' => ['@bar', 1, 1.5, null, null], 'tags' => [['name' => 'a.b', 'priority' => -5], ['name' => 'c', 'event' => 'd']]],
            ]],
        ];
        yield 'keys' => ["1: a\n-1: b\n'2': c\n01: d\nA::b: e\n'': f", [1 => 'a', -1 => 'b', 2 => 'c', '01' => 'd', 'A::b' => 'e', '' => 'f']];
        yield 'numbers' => ["- 007\n- 0x1F\n- 0o17\n- 1_000\n- 1e3\n- +4\n- 1.2.3\n- 12345678901234567890", ['007', 31, 15, 1000, 1000.0, 4, '1.2.3', '12345678901234567890']];
        yield 'words' => ["- TRUE\n- False\n- Null\n- no\n- nullable", [true, false, null, 'no', 'nullable']];
        yield 'number at the start of an item' => ["- -3\n- -a", [-3, '-a']];
        yield 'date' => ['a: 2001-01-02', ['a' => 978393600]];
        yield 'comments' => ["a: b#c\nd: e #f\ng: 'h' # i\nj: # k\nl: 'm # n'", ['a' => 'b#c', 'd' => 'e', 'g' => 'h', 'j' => null, 'l' => 'm # n']];
        yield 'negative key after an empty value' => ["a:\n-1: b", ['a' => null, -1 => 'b']];
        yield 'empty values' => ["a:\nb: {}\nc: []\nd: ''\ne: [a, ]", ['a' => null, 'b' => [], 'c' => [], 'd' => '', 'e' => ['a']]];
        yield 'mapping in a sequence' => ['a: [b: c, d]', ['a' => [['b' => 'c'], 'd']]];
        yield 'text on two lines' => ["a: b\n  c\nd: |\n  e\n  f\n", ['a' => 'b c', 'd' => "e\nf\n"]];
        yield 'alias and merge' => ["a: &x {b: 1}\nc: {<<: *x, d: 2}", ['a' => ['b' => 1], 'c' => ['b' => 1, 'd' => 2]]];
        yield 'line endings and marker' => ["---\r\na: b\r\n", ['a' => 'b']];
        yield 'patterns and hashes' => ['a: [.*, ^/x$, a*b, 0beec7b5]', ['a' => ['.*', '^/x$', 'a*b', '0beec7b5']]];
        yield 'collection on the next line' => ["a:\n    ['b']\nc:\n    { d: 1 }", ['a' => ['b'], 'c' => ['d' => 1]]];
        yield 'start marker' => ["---\na: b", ['a' => 'b']];
        yield 'byte order mark' => ["\u{FEFF}a: b", ['a' => 'b']];
        yield 'escapes' => ['a: "\x41\n\\\\ \""', ['a' => "A\n\\ \""]];
    }

    #[DataProvider('tags')]
    public function testCreatesTaggedValues(string $yaml, mixed $expected)
    {
        self::assertEquals(['a' => $expected], Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
        self::assertSame(serialize(['a' => $expected]), serialize(Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS)));

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Tags support is not enabled.');
        Yaml::parse($yaml);
    }

    public static function tags(): iterable
    {
        yield 'scalar' => ['a: !b 1 # comment', new TaggedValue('b', 1)];
        yield 'scalar in a sequence' => ["a:\n  - !b 1", [new TaggedValue('b', 1)]];
        yield 'scalar in brackets stays a string' => ['a: [!b 1, !c "d"]', [new TaggedValue('b', '1'), new TaggedValue('c', 'd')]];
        yield 'collection' => ['a: [!tagged_iterator { tag: b, index_by: ~ }]', [new TaggedValue('tagged_iterator', ['tag' => 'b', 'index_by' => null])]];
        yield 'block' => ["a: !service\n  class: B\n", new TaggedValue('service', ['class' => 'B'])];
        yield 'block in a sequence' => ["a:\n  - !service\n    class: B\n", [new TaggedValue('service', ['class' => 'B'])]];
        yield 'sequence with the indentation of its key' => ["a: !b\n- c", new TaggedValue('b', ['c'])];
        yield 'no value' => ['a: !abstract', new TaggedValue('abstract', '')];
    }

    public function testKeepsOptions()
    {
        self::assertEquals((object) ['a' => (object) []], Yaml::parse('a: {}', Yaml::PARSE_OBJECT_FOR_MAP));
        self::assertEquals(['a' => new TaggedValue('b', ['c'])], Yaml::parse('a: !b [c]', Yaml::PARSE_CUSTOM_TAGS));
        self::assertEquals(['a' => new DateTimeImmutable('2001-01-02 UTC')], Yaml::parse('a: 2001-01-02', Yaml::PARSE_DATETIME));
        self::assertSame(['a' => [[1]]], (new Parser(3))->parse('a: [[1]]'));

        $this->expectException(InvalidArgumentException::class);
        Yaml::parse('a: b', Yaml::PARSE_DATETIME | Yaml::PARSE_DATETIME_AS_STRING);
    }

    #[DataProvider('errors')]
    public function testKeepsErrors(string $yaml, string $message, int $level = 128)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        (new Parser($level))->parse($yaml);
    }

    public static function errors(): iterable
    {
        yield 'built-in tag' => ['a: !!map {}', 'The built-in tag "!!map" is not implemented'];
        yield 'duplicate key' => ["a: 1\na: 2", 'Duplicate key "a" detected at line 2 (near "a: 2").'];
        yield 'duplicate integer key' => ["1: a\n'1': b", 'Duplicate key "1" detected'];
        yield 'colon' => ['a: b: c', 'A colon cannot be used in an unquoted mapping value at line 1 (near "a: b: c").'];
        yield 'reserved' => ['a: @b', 'The reserved indicator "@" cannot start a plain scalar'];
        yield 'indentation' => ["a:\n    b: 1\n  c: 2", 'Indentation problem'];
        yield 'open sequence' => ['a: [b', 'Malformed inline YAML string'];
        yield 'depth' => ['a: [[[1]]]', 'Maximum nesting depth of 2 exceeded', 2];
        yield 'encoding' => ["a: \xff", 'The YAML value does not appear to be valid UTF-8.'];
    }
}
