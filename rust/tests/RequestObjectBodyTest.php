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
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

final class RequestObjectBodyTest extends TestCase
{
    public function testCompactObjectsKeepBigIntegerDigitsAndDuplicateKeyOrder()
    {
        $body = '{"id":0,"":{"a":1},"id":9223372036854775808,"items":[-9223372036854775809,0,-0],"été":true}';
        $expected = ['id' => '9223372036854775808', '' => ['a' => 1], 'items' => ['-9223372036854775809', 0, 0], 'été' => true];
        $request = new Request(content: $body);
        $first = $request->toArray();
        self::assertSame($expected, $first);
        $first['items'][0] = 3;
        self::assertSame($expected, $request->getPayload()->all());
        self::assertSame($expected, $request->toArray());
    }

    public function testSmallListsUseThePlatformIntegerRange()
    {
        $wide = str_repeat('9', 40);
        $request = new Request(content: '['.\PHP_INT_MIN.','.\PHP_INT_MAX.','.$wide.',-'.$wide.']');
        $expected = [\PHP_INT_MIN, \PHP_INT_MAX, $wide, '-'.$wide];
        self::assertSame($expected, $request->toArray());
        self::assertSame($expected, $request->getPayload()->all());
    }

    #[DataProvider('provideObjectValues')]
    public function testFallbackPreservesTheOriginalBytesAndJsonError(string $value)
    {
        $body = '{"first":1234567890123456789012345,"second":'.$value.'}';
        $request = new Request(content: $body);
        json_decode("\xff");
        try {
            try {
                $expected = json_decode($body, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                foreach (['toArray', 'getPayload'] as $method) {
                    try {
                        $request->$method();
                        self::fail('Expected invalid JSON.');
                    } catch (JsonException $exception) {
                        self::assertSame($error->getCode(), $exception->getCode());
                        self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
                        self::assertSame($error->getMessage(), $exception->getPrevious()->getMessage());
                    }
                }

                return;
            }

            self::assertSame($expected, $request->toArray());
            self::assertSame($expected, $request->getPayload()->all());
        } finally {
            $lastError = json_last_error();
            json_decode('null');
            self::assertSame(\JSON_ERROR_UTF8, $lastError);
            self::assertSame($body, $request->getContent());
        }
    }

    public static function provideObjectValues(): iterable
    {
        yield 'fraction after wide digits' => ['922337203685477580812345.5'];
        yield 'exponent after wide digits' => ['-9223372036854775809123e-6'];
        yield 'signed key' => ['{"-2":"a","02":false}'];
        yield 'escaped key' => ['{"\u0000":"\u00e9"}'];
        yield 'sign only' => ['-'];
        yield 'truncated exponent' => ['1234567890123456789012e'];
        yield 'leading zero' => ['-012345678901234567890'];
        yield 'invalid string' => ["\"\xff\""];
        yield 'unclosed object' => ['{"deep":3'];
        yield 'extra bytes' => ['10}false'];
    }
}
