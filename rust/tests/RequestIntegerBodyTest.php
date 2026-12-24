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
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

final class RequestIntegerBodyTest extends TestCase
{
    public function testLongIntegersKeepTheirSignInListsAndObjects()
    {
        foreach ([19, 20, 31, 32, 33, 63, 64, 65, 4096, 4097, 65520] as $width) {
            $number = '-'.str_repeat('9', $width);
            $request = new Request(content: '{"n":['.$number.',0]}');
            self::assertSame(['n' => [$number, 0]], $request->toArray());
            self::assertSame(['n' => [$number, 0]], $request->getPayload()->all());
        }
    }

    public function testRootScalarUsesTheCompleteToken()
    {
        foreach ([32, 33, 64, 4096, 4097, 65536, 65537] as $length) {
            $digits = str_repeat('8', $length);
            foreach ([[$digits, 'string'], ['-'.$digits, 'string'], [$digits.'.0', 'float'], [$digits.'e0', 'float']] as [$body, $kind]) {
                $request = new Request(content: $body);
                foreach (['toArray', 'getPayload'] as $method) {
                    try {
                        $request->$method();
                        self::fail('Expected a scalar diagnostic.');
                    } catch (JsonException $error) {
                        self::assertSame(sprintf('JSON content was expected to decode to an array, "%s" returned.', $kind), $error->getMessage());
                        self::assertNull($error->getPrevious());
                    }
                }
            }
        }
    }

    public function testInvalidBytesBeforeAndAfterBlockBoundariesReachTheDecoder()
    {
        $digits = str_repeat('7', 4097);
        foreach ([0, 1, 31, 32, 33, 63, 64, 4095, 4096] as $offset) {
            foreach (["\0", "\xff", '/', ':'] as $byte) {
                $body = $digits;
                $body[$offset] = $byte;
                $request = new Request(content: $body);
                try {
                    $request->toArray();
                    self::fail('Expected a decoder error.');
                } catch (JsonException $error) {
                    self::assertInstanceOf(\JsonException::class, $error->getPrevious());
                }
            }
        }
    }

    public function testLeadingZeroAndIncompleteExponentAreInvalid()
    {
        $digits = str_repeat('8', 4097);
        foreach (['0'.$digits, '-0'.$digits, $digits.'e-', $digits.'.', '["ok",'.$digits.'x]'] as $body) {
            try {
                (new Request(content: $body))->getPayload();
                self::fail('Expected malformed JSON.');
            } catch (JsonException $error) {
                self::assertInstanceOf(\JsonException::class, $error->getPrevious());
            }
        }
    }
}
