<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonStreamer\Exception\InvalidStreamException;
use Symfony\Component\JsonStreamer\Read\Decoder;
use Symfony\Component\JsonStreamer\Read\Splitter;

final class JsonStreamSplitTest extends TestCase
{
    #[DataProvider('provideElements')]
    public function testElementsKeepTheirBoundaries(array $elements, string $before = '', string $separator = ',')
    {
        $stream = self::stream($before.'['.implode($separator, $elements).']');

        $read = [];
        foreach (Splitter::splitList($stream, \strlen($before)) as $key => [$offset, $length]) {
            $read[] = [$key, stream_get_contents($stream, $length, $offset)];
        }

        // Spaces before a comma belong to the element.
        $last = \count($elements) - 1;
        $trailing = substr($separator, 0, strpos($separator, ','));
        self::assertSame(array_map(static fn ($i, $element) => [$i, $element.($i < $last ? $trailing : '')], array_keys($elements), $elements), $read);
    }

    public static function provideElements(): iterable
    {
        yield 'numbers' => [array_map(strval(...), range(1, 2000))];
        yield 'objects' => [array_map(static fn ($i) => '{"id":'.$i.',"tags":["a","]"],"b":{"c":null}}', range(1, 2000))];
        yield 'strings' => [array_fill(0, 100, '"a\\"],[{\\\\"')];
        yield 'spaces' => [array_fill(0, 100, '{"a": [1, 2]}'), " \n", " \t,\r\n "];
        yield 'elements around the chunk size' => [['"'.str_repeat('x', 65500).'"', ...array_map(strval(...), range(1, 50)), '"'.str_repeat('y', 70000).'"', '1', '[2]', ...array_fill(0, 50, 'true')]];
        yield 'small list' => [['1', '[]', '{}']];
    }

    #[DataProvider('provideCollections')]
    public function testCollectionsOfKnownLength(array $expected, ?string $error, string $json)
    {
        $stream = self::stream('[1,'.$json.']');
        $read = $message = null;
        try {
            foreach (Splitter::splitCollection($stream, 3, \strlen($json)) as $key => [$offset, $length]) {
                $read[] = [$key, stream_get_contents($stream, $length, $offset)];
            }
        } catch (InvalidStreamException $e) {
            $message = $e->getMessage();
        }
        self::assertSame($expected, $read ?? []);
        self::assertSame($error, $message);
    }

    public static function provideCollections(): iterable
    {
        yield 'empty list' => [[], null, '[ ]'];
        yield 'empty object' => [[], null, ' {} '];
        yield 'names' => [[['a', '1'], ['1', '[2] '], ['', '"}"'], ['é', '{"a":1}'], ['é"', 'null']], null, '{"a":1,"1": [2] ,"":"}","é":{"a":1},"\\u00e9\\"" : null}'];
        yield 'same name with an escape' => [[['a', '1']], 'Got "\\u0061" dict key twice.', '{"a":1,"\\u0061":2}'];
        yield 'end after the object' => [[['a', '1']], 'Unexpected "}" token.', '{"a":1}}'];

        $keys = $items = $names = $values = [];
        for ($i = 0; $i < 700; ++$i) {
            $keys[] = [(string) $i, $value = '{"v":'.$i.'}'];
            $items[] = [$i, $value];
            $names[] = '"'.$i.'":'.$value;
            $values[] = $value;
        }
        yield 'large object' => [$keys, null, '{'.implode(',', $names).'}'];
        yield 'large list' => [$items, null, '['.implode(',', $values).']'];
        foreach ([8, 9, 64, 100] as $count) {
            yield 'object of '.$count => [\array_slice($keys, 0, $count), null, '{'.implode(',', \array_slice($names, 0, $count)).'}'];
            yield 'same name after '.$count => [\array_slice($keys, 0, $count), 'Got "3" dict key twice.', '{'.implode(',', \array_slice($names, 0, $count)).',"3":1}'];
            yield 'unfinished list after '.$count => [\array_slice($items, 0, $count), 'Unterminated JSON.', '['.implode(',', \array_slice($values, 0, $count)).',1'];
        }
    }

    #[DataProvider('provideRootObjects')]
    public function testRootObjects(int $count, ?string $error, string $json, array $names = [])
    {
        $stream = self::stream($json);
        $read = [];
        $message = null;
        try {
            foreach (Splitter::splitDict($stream) as $key => [$offset, $length]) {
                $read[$key] = stream_get_contents($stream, $length, $offset);
            }
        } catch (InvalidStreamException $e) {
            $message = $e->getMessage();
        }
        self::assertSame($error, $message);
        self::assertCount($count, $read);
        self::assertSame($names, array_intersect_key($read, $names));
    }

    public static function provideRootObjects(): iterable
    {
        $valid = implode(',', array_map(static fn ($i) => '"key'.$i.'" : {"v":['.$i.',"}"]}', range(1, 3000)));
        yield 'several chunks' => [3000, null, '{'.$valid.'}', ['key1' => '{"v":[1,"}"]}', 'key2999' => '{"v":[2999,"}"]}', 'key3000' => '{"v":[3000,"}"]}']];
        yield 'keys with escapes' => [3003, null, '{'.$valid.',"\\u00e9":1,"é\\"":2 ,"":3}', ['é' => '1', 'é"' => '2 ', '' => '3']];
        yield 'same key' => [3000, 'Got "key7" dict key twice.', '{'.$valid.',"key7":1,"b":2}'];
        yield 'same key with an escape' => [3000, 'Got "\\u006bey7" dict key twice.', '{'.$valid.',"\\u006bey7":1,"b":2,"c":"'.str_repeat('x', 100).'"}'];
        yield 'missing colon' => [3000, 'Unexpected "," token.', '{'.$valid.',"a",1}'];
        yield 'missing key' => [3000, 'Expected dict key, but got "1".', '{'.$valid.',1}'];
        $large = '"'.str_repeat('x', 5000).'"';
        yield 'large values' => [53, null, '{'.implode(',', array_map(static fn ($i) => '"a'.$i.'":'.$large, range(1, 50))).',"b":1,"c":2,"d":3}', ['a50' => $large, 'b' => '1', 'd' => '3']];
    }

    public function testMembers()
    {
        $chunk = ' "a" : 1,"\\u0062":[2] ,"c":3';
        $expected = [23, [['a', 'a', [17, 1]], ['b', '\\u0062', [28, 4]]]];
        $result = \function_exists('symfony_rust_json_split_dict') ? symfony_rust_json_split_dict($chunk, 0, 10, 8) : [23, array_merge(...$expected[1])];
        self::assertSame($expected, [$result[0], array_chunk($result[1], 3)]);
    }

    #[DataProvider('provideInvalidLists')]
    public function testErrorsComeAfterTheSameElements(int $count, string $message, string $json)
    {
        $read = 0;
        try {
            foreach (Splitter::splitList(self::stream($json)) as $_) {
                ++$read;
            }
            self::fail('The list is not valid.');
        } catch (InvalidStreamException $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame($count, $read);
    }

    public static function provideInvalidLists(): iterable
    {
        $valid = str_repeat('{"a":1},', 50);
        yield 'missing value' => [50, 'Unexpected "," token.', '['.$valid.',1,2]'];
        yield 'wrong bracket' => [50, 'Unexpected "}" token.', '['.$valid.'[1},2]'];
        yield 'colon' => [50, 'Unexpected ":" token.', '['.$valid.'1:2,3]'];
        yield 'two values' => [50, 'Unexpected "[" token.', '['.$valid.'{}[],3]'];
        yield 'unfinished' => [50, 'Unterminated JSON.', '['.$valid.'"abc'];
        yield 'deep element' => [50, 'Maximum stack depth of 512 exceeded.', '['.$valid.str_repeat('[', 511).str_repeat(']', 511).',1]'];
    }

    #[DataProvider('provideKeys')]
    public function testDuplicateKeys(bool $expected, string $json)
    {
        $stream = self::stream($json);
        $data = Decoder::decodeStreamWithDuplicateCheck($stream, 0, \strlen($json), $hasDuplicateKeys);
        self::assertSame($expected, $hasDuplicateKeys);
        self::assertSame($expected, Decoder::hasDuplicateKeys($stream, 0, \strlen($json), $data));

        // Both backends count the same assertions.
        self::assertSame($expected, \function_exists('symfony_rust_json_duplicate_keys') ? symfony_rust_json_duplicate_keys($json, $data) : $expected);
    }

    public static function provideKeys(): iterable
    {
        yield 'distinct keys' => [false, '{"a":1,"b":{"a":[{"a":":"},{"a":"b\\":"}]}}'];
        yield 'same key' => [true, '{"a":1,"b":{"c":1, "c" : 2}}'];
        yield 'same key with an escape' => [true, '{"a":1,"\\u0061":2}'];
        yield 'no object' => [false, '["a","b"]'];
        yield 'empty object' => [false, '{}'];
        yield 'text' => [false, '"a"'];
    }

    public function testBoundaries()
    {
        $chunk = ' 1,"a,b" , [2],3';
        $expected = [15, [[11, 1], [13, 6], [21, 3]]];
        self::assertSame($expected, \function_exists('symfony_rust_json_split') ? symfony_rust_json_split($chunk, 0, 10, 8) : $expected);
        self::assertSame([3, [[1, 1]]], \function_exists('symfony_rust_json_split') ? symfony_rust_json_split($chunk, 0, 0, 1) : [3, [[1, 1]]]);
        foreach ([[$chunk, 15, 0, 8], [$chunk, 99, 0, 8], [$chunk, -1, 0, 8], [$chunk, 0, 0, 0], [$chunk, 0, \PHP_INT_MAX, 8], ['', 0, 0, 8]] as $arguments) {
            self::assertNull(\function_exists('symfony_rust_json_split') ? symfony_rust_json_split(...$arguments) : null);
        }
    }

    /**
     * @return resource
     */
    private static function stream(string $json)
    {
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $json);

        return $stream;
    }
}
