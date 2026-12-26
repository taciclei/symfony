<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonPath\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonPath\Exception\InvalidJsonStringInputException;
use Symfony\Component\JsonPath\Exception\JsonCrawlerException;
use Symfony\Component\JsonPath\FunctionReturnType;
use Symfony\Component\JsonPath\JsonCrawler;

final class JsonPathQueryTest extends TestCase
{
    private const JSON = '{"items":[{"id":1,"price":1.5,"name":"é","tags":["a","b"]},{"id":2,"price":3,"name":"xyz","tags":[]},{"id":3,"price":null}],"0":{"007":1,"7":2,"-0":3,"":4},"empty":{}}';

    #[DataProvider('provideQueries')]
    public function testFind(string $query, array $expected)
    {
        self::assertNative(true, $query);
        self::assertSame($expected, (new JsonCrawler(self::JSON))->find($query));
    }

    public static function provideQueries(): iterable
    {
        yield 'root member' => ['$.empty', [[]]];
        yield 'missing' => ['$.items[0].none', []];
        yield 'index' => ['$.items[-1].id', [3]];
        yield 'names' => ["\$.items[0]['id','name']", [1, 'é']];
        yield 'slice' => ['$.items[::-1].id', [3, 2, 1]];
        yield 'slices' => ['$.items[0:1, 1:3].id', [1, 2, 3]];
        yield 'numeric keys' => ["\$['0']", [['007' => 1, 7 => 2, '-0' => 3, '' => 4]]];
        yield 'numeric name' => ["\$['0']['7']", [2]];
        yield 'descendants' => ['$..id', [1, 2, 3]];
        yield 'comparison' => ['$.items[?@.price >= 1.5].id', [1, 2]];
        yield 'integer and float' => ['$.items[?@.price == 3.0].id', [2]];
        yield 'missing is not null' => ['$.items[?@.price == null].id', [3]];
        yield 'existence' => ['$.items[?@.tags].id', [1, 2]];
        yield 'negation' => ['$.items[?!@.tags].id', [3]];
        yield 'logic' => ['$.items[?(@.id == 1 || @.id == 2) && @.price > 2].id', [2]];
        yield 'length' => ['$.items[?length(@.name) == 1].id', [1]];
        yield 'count' => ['$.items[?count(@.tags) == 0].id', [3]];
    }

    #[DataProvider('provideQueriesOfPhp')]
    public function testFindInPhp(string $query, array $expected)
    {
        self::assertNative(false, $query);
        self::assertSame($expected, (new JsonCrawler(self::JSON))->find($query));
    }

    public static function provideQueriesOfPhp(): iterable
    {
        yield 'regular expression' => ["\$.items[?match(@.name, 'x.*')].id", [2]];
        yield 'absolute query' => ['$.items[?@.id == $.items[1].id].id', [2]];
        yield 'arrays' => ['$.items[?@.tags == @.tags].id', [1, 2, 3]];
        yield 'escape' => ['$.items[0]["\\u0069d"]', [1]];
    }

    #[DataProvider('provideRefusedQueries')]
    public function testRefusedQuery(string $query)
    {
        self::assertNative(false, $query);
        $this->expectException(JsonCrawlerException::class);
        (new JsonCrawler(self::JSON))->find($query);
    }

    public static function provideRefusedQueries(): iterable
    {
        yield 'several brackets' => ["\$.items[?@['tags'][0] == 'a']"];
        yield 'negative number before an operator' => ['$.items[?@.id == -1 && @.price]'];
        yield 'negative decimal before an operator' => ['$.items[?@.id > -1.5||@.price]'];
        yield 'long chain' => ['$[?'.implode('&&', array_fill(0, 102, '@')).']'];
    }

    public function testMetadataOfAStandardFunction()
    {
        $crawler = new JsonCrawler(self::JSON, null, ['length' => ['return_type' => FunctionReturnType::Logical]]);
        $this->expectException(JsonCrawlerException::class);
        $crawler->find('$.items[?length(@.name) == 1]');
    }

    public function testNodesShareTheirObjects()
    {
        $tree = ['id' => 0];
        for ($i = 0; $i < 12; ++$i) {
            $tree = ['id' => $i, 'children' => [$tree, $tree]];
        }
        $crawler = new JsonCrawler(json_encode($tree));
        self::assertNative(true, '$..*', json_encode($tree));
        $memory = memory_get_usage();
        $nodes = $crawler->find('$..*');
        self::assertLessThan(20_000_000, memory_get_usage() - $memory);
        self::assertCount(20476, $nodes);
    }

    public function testDeepDocument()
    {
        $json = str_repeat('{"a":', 300).'1'.str_repeat('}', 300);
        self::assertNative(false, '$..a', $json);
        self::assertCount(300, (new JsonCrawler($json))->find('$..a'));
    }

    public function testInvalidJson()
    {
        self::assertNative(false, '$.a', '{"a":');
        $this->expectException(InvalidJsonStringInputException::class);
        (new JsonCrawler('{"a":'))->find('$.a');
    }

    public function testDecodingKeepsTheLastJsonError()
    {
        json_decode('{');
        (new JsonCrawler(self::JSON))->find('$.items[0].id');
        self::assertSame(\JSON_ERROR_SYNTAX, json_last_error());
        try {
            (new JsonCrawler('"'."\xff".'"'))->find('$.a');
            self::fail('The text is not valid.');
        } catch (InvalidJsonStringInputException) {
            self::assertSame(\JSON_ERROR_SYNTAX, json_last_error());
        }
    }

    public function testNodeBudget()
    {
        $json = json_encode(array_fill(0, 2000, 0));
        $query = '$['.implode(',', array_fill(0, 90, '0:1')).']';
        self::assertNative(false, $query, $json);
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');
        (new JsonCrawler($json))->find($query);
    }

    public function testResultsAreIndependent()
    {
        $crawler = new JsonCrawler(self::JSON);
        $first = $crawler->find('$.items[0]');
        $first[0]['tags'][] = 'c';
        self::assertSame([['a', 'b']], $crawler->find('$.items[0].tags'));
    }

    private static function assertNative(bool $native, string $query, string $json = self::JSON): void
    {
        self::assertTrue(!\function_exists('symfony_rust_json_path') || $native === (null !== symfony_rust_json_path($query, $json, true)));
    }
}
