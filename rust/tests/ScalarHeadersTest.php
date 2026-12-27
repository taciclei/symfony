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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class ScalarHeadersTest extends TestCase
{
    #[DataProvider('scalars')]
    public function testAFieldIsStoredAsAStringAndAListIsStoredUnchanged(int|float|bool|null $value, ?string $stored)
    {
        $headers = ['X_Before' => 'text', 'X-Value' => $value, 'X-List' => [$value, 'last']];
        foreach ([new HeaderBag($headers), (new Response('', 200, $headers))->headers, (new JsonResponse([], 201, $headers))->headers] as $bag) {
            self::assertSame([$stored], $bag->all('x-value'));
            self::assertSame([$value, 'last'], $bag->all('X_LIST'));
            self::assertSame($stored, $bag->get('X-Value'));
        }
    }

    public static function scalars(): iterable
    {
        yield [42, '42'];
        yield [\PHP_INT_MIN, (string) \PHP_INT_MIN];
        yield [true, '1'];
        yield [false, ''];
        yield [1.5, '1.5'];
        yield [-0.0, '-0'];
        yield [\INF, 'INF'];
        yield [null, null];
    }

    public function testNumbersNeverReachTheParsedFields()
    {
        $bag = new HeaderBag(['Cache-Control' => 5, 'X-Total-Count' => 3]);
        self::assertSame(['cache-control' => ['5'], 'x-total-count' => ['3']], $bag->all());
        self::assertTrue($bag->hasCacheControlDirective('5'));
        $headers = (new Response('', 200, ['ETag' => 7, 'Cache-Control' => ['public', 9]]))->headers;
        self::assertSame(['7'], $headers->all('etag'));
        self::assertSame('9, public', $headers->get('cache-control'));
    }

    public function testCachedEntriesKeepTheirIntegerStatus()
    {
        $entry = unserialize(serialize(['content-type' => ['application/json'], 'X-Status' => [200], 'age' => [12]]));
        $headers = (new Response(null, 200, $entry))->headers;
        self::assertSame([200], $headers->all('x-status'));
        self::assertSame([12], $headers->all('age'));
        self::assertSame(['X-Status'], array_values(array_filter(array_keys($headers->allPreserveCase()), static fn (string $name): bool => str_starts_with($name, 'X'))));
    }
}
