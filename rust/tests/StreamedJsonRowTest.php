<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;

final class StreamedJsonRowTest extends TestCase
{
    public function testRowsReachTheBufferBeforeTheGeneratorAdvances()
    {
        $chunks = [];
        $observed = [];
        $rows = (static function () use (&$observed, &$chunks) {
            yield ['id' => 1, 'meta' => [null, true, false]];
            $observed[] = $chunks;
            yield ['id' => 2];
            $observed[] = $chunks;
        })();
        ob_start(static function (string $chunk) use (&$chunks): string {
            if ('' !== $chunk) {
                $chunks[] = $chunk;
            }

            return '';
        }, 1);
        try {
            (new StreamedJsonResponse($rows))->sendContent();
        } finally {
            ob_end_clean();
        }

        $first = ['[', '{"id":1,"meta":[null,true,false]}'];
        $second = [...$first, ',', '{"id":2}'];
        self::assertSame([$first, $second], $observed);
        self::assertSame([...$second, ']'], $chunks);
    }

    public function testEncoderOptionsApplyToNestedRowsAndNumericMapKeys()
    {
        $row = ['name' => 'café/', 'code' => '12', 'price' => 1.0, 'nested' => [7 => "a\0b"]];
        $flags = \JSON_NUMERIC_CHECK | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;
        $expected = '{"name":"café/","code":12,"price":1.0,"nested":{"7":"a\u0000b"}}';
        self::assertSame($expected, $this->render($row, $flags));
        self::assertSame('{"012":'.$expected.'}', $this->render((static function () use ($row) { yield '012' => $row; })(), $flags));
    }

    public function testEachRowCanSwitchBetweenPlainAndExpandableData()
    {
        $object = (object) ['value' => 2];
        $rows = (static function () use (&$object) {
            yield ['value' => 1];
            yield ['child' => &$object];
            yield ['items' => (static function () { yield 3; })()];
            yield ['value' => '__symfony_json__'];
            yield ['value' => 4];
        })();

        self::assertSame('[{"value":1},{"child":{"value":2}},{"items":[3]},{"value":"__symfony_json__"},{"value":4}]', $this->render($rows));
        self::assertSame('__symfony_json__', $object);
    }

    public function testPlaceholderSplittingAlsoAppliesAfterEscapingOrInvalidUtf8Removal()
    {
        // Symfony splits the encoded bytes even without an object to insert.
        foreach ([['value' => 'prefix"__symfony_json__'], ['text' => "__symfony_\xffjson__"]] as $row) {
            self::assertSame('}', $this->render($row, \JSON_INVALID_UTF8_IGNORE));
            self::assertSame('[}]', $this->render((static function () use ($row) { yield $row; })(), \JSON_INVALID_UTF8_IGNORE));
        }
    }

    public function testSparseObjectRowsKeepSharedBranchesAndObjectOrder()
    {
        $first = (object) ['id' => 1];
        $second = (object) ['id' => 2];
        $shared = [-3 => $first, "a\0b" => [5 => $second]];
        $row = ['a' => $shared, 99 => false, 'b' => $shared];
        unset($row[99]);
        $rows = (static function () use ($row, $second) {
            yield $row;
            $second->id = 3;
            yield $row;
        })();
        $before = json_encode($row, \JSON_THROW_ON_ERROR);
        $content = $this->render($rows);
        self::assertSame('['.$before.','.json_encode($row, \JSON_THROW_ON_ERROR).']', $content);
        self::assertSame($first, $row['b'][-3]);
        self::assertSame($second, $row['a']["a\0b"][5]);
        self::assertSame(3, $second->id);
    }

    public function testReferenceAfterAnObjectRestartsTheWalkWithoutDuplicateOutput()
    {
        $first = (object) ['first' => true];
        $last = (object) ['last' => true];
        $row = [$first, ['object' => &$last]];
        self::assertSame('[{"first":true},{"object":{"last":true}}]', $this->render($row));
        self::assertSame($first, $row[0]);
        self::assertSame('__symfony_json__', $last);
    }

    public function testLaterObjectsSeeChangesMadeByEarlierSerializers()
    {
        $later = (object) ['value' => 'before'];
        $first = new class($later) implements JsonSerializable {
            public function __construct(private object $later)
            {
            }

            public function jsonSerialize(): mixed
            {
                $this->later->value = 'after';

                return 1;
            }
        };
        self::assertSame('[1,{"value":"after"}]', $this->render([$first, $later]));
    }

    public function testEncoderFailureLeavesTheCompletePreviousRowAndComma()
    {
        $rows = (static function () {
            yield ['ok' => true];
            yield ['bad' => "\xff"];
            throw new LogicException('The generator must stop at the failed row.');
        })();
        $response = new StreamedJsonResponse($rows);
        ob_start();
        try {
            try {
                $response->sendContent();
                self::fail('Invalid UTF-8 must fail.');
            } catch (JsonException $e) {
                self::assertSame(\JSON_ERROR_UTF8, $e->getCode());
            }
            self::assertSame('[{"ok":true},', ob_get_contents());
            self::assertSame($response, $response->sendContent());
            self::assertSame('[{"ok":true},', ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    private function render(iterable $data, int $flags = 0): string
    {
        ob_start();
        try {
            (new StreamedJsonResponse($data, encodingOptions: $flags))->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
