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

final class RequestScalarBodyTest extends TestCase
{
    #[DataProvider('provideScalars')]
    public function testScalarIsRejectedByBothReadersWithoutChangingJsonError(string $text, string $kind)
    {
        $request = new Request(content: $text);
        json_decode("\xff");
        try {
            foreach (['toArray', 'getPayload'] as $method) {
                try {
                    $request->$method();
                    self::fail('A scalar cannot represent a request array.');
                } catch (JsonException $error) {
                    self::assertSame(sprintf('JSON content was expected to decode to an array, "%s" returned.', $kind), $error->getMessage());
                    self::assertSame(0, $error->getCode());
                    self::assertNull($error->getPrevious());
                }
                self::assertSame(\JSON_ERROR_UTF8, json_last_error());
            }
        } finally {
            json_decode('null');
        }
    }

    public static function provideScalars(): iterable
    {
        yield 'false' => ['false', 'bool'];
        yield 'whitespace' => ["\ttrue \n\r", 'bool'];
        yield 'null' => ['null', 'null'];
        yield 'negative zero' => ['-0', 'int'];
        yield 'platform minimum' => [(string) \PHP_INT_MIN, 'int'];
        yield 'platform maximum' => [(string) \PHP_INT_MAX, 'int'];
        yield 'large positive' => [\PHP_INT_MAX.'0', 'string'];
        yield 'large negative' => [\PHP_INT_MIN.'0', 'string'];
        yield 'fraction' => ['-0.007', 'float'];
        yield 'underflow' => ['1.20E-4000', 'float'];
        yield 'overflow' => ['-8e+4000', 'float'];
        yield 'wide mantissa' => [\PHP_INT_MAX.'0.1', 'float'];
        yield 'empty string' => ['""', 'string'];
        yield 'multibyte' => ['"été 🐘"', 'string'];
        yield 'escaped' => ['"\u0000\n"', 'string'];
        yield 'short limit' => [str_repeat(' ', 4092).'true', 'bool'];
        yield 'long fallback' => [str_repeat(' ', 4093).'true', 'bool'];
    }

    #[DataProvider('provideInvalidTokens')]
    public function testBadTokenPreservesThePhpDecoderException(string $text)
    {
        try {
            json_decode($text, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
            self::fail('Expected malformed JSON.');
        } catch (\JsonException $expected) {
            $request = new Request(content: $text);
            foreach (['getPayload', 'toArray'] as $method) {
                try {
                    $request->$method();
                    self::fail('Expected a wrapped decoder exception.');
                } catch (JsonException $error) {
                    self::assertSame('Could not decode request body.', $error->getMessage());
                    self::assertSame($expected->getCode(), $error->getCode());
                    self::assertInstanceOf(\JsonException::class, $error->getPrevious());
                    self::assertSame($expected->getMessage(), $error->getPrevious()->getMessage());
                }
            }
        }
    }

    public static function provideInvalidTokens(): iterable
    {
        foreach (['+0', '-01', '00.1', '0.', '1.e3', '2e+', '-2e1.2', "false\0", "\vnull", 'true true', '"\udfff"', "\"\xff\"", '"a"b"', "\"a\n\""] as $text) {
            yield [$text];
        }
    }

    public function testFormPreservesTheStreamForLaterScalarReads()
    {
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, 'false');
            fseek($stream, 2);
            $request = new Request(request: ['name' => 'example'], content: $stream);
            $bag = $request->getPayload();
            self::assertNotSame($request->request, $bag);
            $bag->set('name', 'changed');
            self::assertSame('example', $request->request->get('name'));
            self::assertSame(2, ftell($stream));
            $request->request->remove('name');
            foreach (['getPayload', 'toArray'] as $method) {
                try {
                    $request->$method();
                    self::fail('The stream contains a scalar.');
                } catch (JsonException $error) {
                    self::assertSame('JSON content was expected to decode to an array, "bool" returned.', $error->getMessage());
                    self::assertSame(5, ftell($stream));
                }
            }
        } finally {
            fclose($stream);
        }
    }

    public function testLongKeysAndSimpleEscapesPreserveBytesAndDuplicateOrder()
    {
        $raw = str_repeat('é', 512).'🐘';
        $name = $raw."\n";
        $key = $raw.'\n';
        $text = str_repeat('one\ntwo\t', 128);
        $body = '{"'.$key.'":"old","second":"'.$text.'","'.$key.'":"\/\"\\\\\b\f\n\r\t"}';
        $expected = [$name => "/\"\\\x08\x0c\n\r\t", 'second' => str_repeat("one\ntwo\t", 128)];
        $request = new Request(content: $body);
        self::assertSame($expected, $request->toArray());
        self::assertSame($expected, $request->getPayload()->all());
    }

    public function testBlockBoundariesPreserveUtf8AndFallbackErrors()
    {
        foreach ([30, 31, 32, 60, 61, 62, 63, 64, 65, 127, 128, 4095, 65520] as $n) {
            $prefix = str_repeat('a', $n);
            $text = $prefix.'🐘';
            $request = new Request(content: '["'.$text.'","'.$prefix.'\n\u0000"]');
            self::assertSame([$text, $prefix."\n\0"], $request->toArray());
            self::assertSame([$text, $prefix."\n\0"], $request->getPayload()->all());
            foreach (["\xf0\x9f", "\x80", "\xed\xa0\x80"] as $bad) {
                try {
                    (new Request(content: '{"key":"'.$prefix.$bad.'"}'))->toArray();
                    self::fail('An invalid UTF-8 sequence was accepted.');
                } catch (JsonException $error) {
                    self::assertSame(\JSON_ERROR_UTF8, $error->getCode());
                    self::assertInstanceOf(\JsonException::class, $error->getPrevious());
                }
            }
        }
    }
}
