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
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponseHeaderWritesTest extends TestCase
{
    private const DATE = 'Tue, 15 Nov 1994 08:12:31 GMT';

    #[DataProvider('provideLines')]
    public function testCacheControlReplacesEveryDirective(string|array|null $line, string $expected, ?string $maxAge)
    {
        $headers = new ResponseHeaderBag(['Cache-Control' => 'public, max-age=60', 'Date' => self::DATE]);
        $copy = clone $headers;
        $headers->set('cache_control', $line);

        self::assertSame($expected, $headers->get('Cache-Control'));
        self::assertSame($maxAge, $headers->getCacheControlDirective('max-age'));
        self::assertSame(['Cache-Control' => [$expected], 'Date' => [self::DATE]], $headers->allPreserveCase());
        self::assertSame('max-age=60, public', $copy->get('Cache-Control'));

        $headers->addCacheControlDirective('no-transform');
        self::assertTrue($headers->hasCacheControlDirective('no-transform'));
    }

    public static function provideLines(): iterable
    {
        yield 'sorted' => ['public, max-age=3', 'max-age=3, public', '3'];
        yield 'private by default' => ['max-age=3', 'max-age=3, private', '3'];
        yield 'shared' => ['s-maxage=3', 's-maxage=3', null];
        yield 'last value' => ['max-age=3, max-age=4', 'max-age=4, private', '4'];
        yield 'lines' => [['public', 'max-age=5'], 'max-age=5, public', '5'];
        yield 'quoted' => ['private="a, b", max-age=6', 'max-age=6, private="a, b"', '6'];
        yield 'empty' => ['', 'no-cache, private', null];
        yield 'null' => [null, 'no-cache, private', null];
    }

    public function testValidatorsKeepOrChangeTheDefaultDirectives()
    {
        $headers = new ResponseHeaderBag(['Date' => self::DATE]);
        $headers->set('ETag', '"a"');
        self::assertSame('no-cache, private', $headers->get('Cache-Control'));
        $headers->set('LAST_MODIFIED', self::DATE);
        self::assertSame('private, must-revalidate', $headers->get('Cache-Control'));
        $headers->remove('last-modified');
        $headers->set('etag', '"b"');
        self::assertSame('no-cache, private', $headers->get('Cache-Control'));
        $headers->set('Cache-Control', 'public');
        $headers->set('Expires', self::DATE);
        self::assertSame(['Date' => [self::DATE], 'Cache-Control' => ['public'], 'etag' => ['"b"'], 'Expires' => [self::DATE]], $headers->allPreserveCase());
    }

    public function testListsAreReindexedAndRestoredListsAreRead()
    {
        $headers = new ResponseHeaderBag(unserialize(serialize(['cache-control' => ['public', 'max-age=3'], 'x-list' => ['a', 'b'], 'date' => [self::DATE]])));
        self::assertSame('max-age=3, public', $headers->get('Cache-Control'));
        self::assertSame(['a', 'b'], $headers->all('X-List'));

        foreach ([$headers, new HeaderBag()] as $bag) {
            $bag->set('X-List', [3 => 'c', 1 => 'd']);
            self::assertSame(['c', 'd'], $bag->all('x_list'));
            $bag->set('X-List', ['e'], false);
            self::assertSame(['c', 'd', 'e'], $bag->all('X-List'));
        }
    }

    public function testRemovalClearsRelatedStateAndKeepsClones()
    {
        $headers = new ResponseHeaderBag(['X-A' => 'b', 'Cache-Control' => 'public', 'Date' => self::DATE]);
        $copy = clone $headers;
        $headers->remove('x_a');
        $headers->remove('CACHE-CONTROL');
        $headers->remove('missing');
        self::assertSame(['Date' => [self::DATE]], $headers->allPreserveCase());
        self::assertFalse($headers->hasCacheControlDirective('public'));
        self::assertSame(['X-A' => ['b'], 'Cache-Control' => ['public'], 'Date' => [self::DATE]], $copy->allPreserveCase());

        $headers->remove('Date');
        self::assertNotSame(self::DATE, $headers->get('Date'));
        self::assertTrue($headers->has('Date'));

        $request = new HeaderBag(['Cache-Control' => 'max-age=3', '1' => 'one']);
        $request->remove('cache-control');
        $request->remove('1');
        self::assertSame([], $request->all());
        self::assertFalse($request->hasCacheControlDirective('max-age'));
    }
}
