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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class PathReadTest extends TestCase
{
    #[DataProvider('provideQueries')]
    public function testQueryBytesAndOrdering(?string $raw, string $normalized)
    {
        $request = new Request(server: ['QUERY_STRING' => $raw]);
        self::assertSame($normalized, Request::normalizeQueryString($raw));
        self::assertSame('' === $normalized ? null : $normalized, $request->getQueryString());
        self::assertSame($raw, $request->server->get('QUERY_STRING'));
        $request->server->set('QUERY_STRING', 'q=changed');
        self::assertSame('q=changed', $request->getQueryString());
    }

    public static function provideQueries(): iterable
    {
        yield [null, ''];
        yield ['', ''];
        yield ['&&=ignored', ''];
        yield ['b=%ff&a=a+b&flag&b=%00%FF', 'a=a%20b&b=%00%FF&flag='];
        yield ['a.b=3&a+b=1&a%2Bb=2', 'a%20b=1&a%2Bb=2&a.b=3'];
        yield ['a[]=%26&b=1&%61%5B%5D=%3D', 'a%5B0%5D=%26&a%5B1%5D=%3D&b=1'];
        yield ['a=%23+%2f+~&b=%zz%4', 'a=%23%20%2F%20~&b=%25zz%254'];
        yield ['q=%25&q=%26&a=%2b', 'a=%2B&q=%26'];
        yield ['page=1&tag[]=one&tag=two', 'page=1&tag=two'];
        yield ['tag=one&tag[]=two', 'tag%5B0%5D=two'];
        yield ['10=b&2=a&foo[bar][x]=3', '2=a&10=b&foo%5Bbar%5D%5Bx%5D=3'];
        yield ["q=abc\0xyz&x%00y=v", 'q=abc&x=v'];
        yield [str_repeat('q=x&', 49).'q=y', 'q=y'];
        yield ['q='.str_repeat('x', 8192), 'q='.str_repeat('x', 8192)];
        $items = array_fill(0, 48, 'x');
        yield [implode('&', array_fill(0, 48, 'q[]=x')), http_build_query(['q' => $items], '', '&', \PHP_QUERY_RFC3986)];
    }

    #[DataProvider('providePaths')]
    public function testPathPublicationAndCacheOrder(string $uri, string $base, string $directory, string $path)
    {
        foreach (['getPathInfo', 'getBaseUrl', 'getBasePath', 'getRequestUri'] as $first) {
            $server = [
                'SCRIPT_NAME' => '/site/front.php',
                'SCRIPT_FILENAME' => '/var/www/site/front.php',
                'REQUEST_URI' => $uri,
            ];
            $request = new Request(server: $server);
            $request->$first();
            self::assertSame(explode('#', $uri)[0], $request->server->get('REQUEST_URI'));
            self::assertSame($uri, $server['REQUEST_URI']);
            self::assertSame($base, $request->getBaseUrl());
            self::assertSame($directory, $request->getBasePath());
            self::assertSame($path, $request->getPathInfo());
            $request->server->set('REQUEST_URI', '/later');
            self::assertSame($path, $request->getPathInfo());
            self::assertSame('/later', $request->duplicate()->getPathInfo());
        }
    }

    public static function providePaths(): iterable
    {
        yield ['/site/front.php?x=3#part', '/site/front.php', '/site', '/'];
        yield ['/site/front.php/item%20x?x=3#part', '/site/front.php', '/site', '/item%20x'];
        yield ['/site/front.php-extra', '/site', '/site', '/front.php-extra'];
        yield ['/site/other', '/site', '/site', '/other'];
        yield ['/%73ite/front.php/index', '/%73ite/front.php', '/%73ite', '/index'];
        yield ['/other/site/front.php/path', '/other/site/front.php', '/other/site', '/path'];
        yield ['//host/site/front.php', '', '', '//host/site/front.php'];
        yield ["/\r\n\t\\host/site/front.php", '', '', "/\r\n\t\\host/site/front.php"];
        yield ["/site/front.php/\xff\0", '/site/front.php', '/site', "/\xff\0"];
    }

    public function testAliasedServerEntriesRemainLive()
    {
        $raw = '/one?q=0#fragment';
        $query = 'q=0';
        $request = new Request(server: ['REQUEST_URI' => &$raw, 'QUERY_STRING' => &$query]);
        self::assertSame('/one', $request->getPathInfo());
        self::assertSame('/one?q=0', $raw);
        self::assertSame('q=0', $request->getQueryString());
        $query = 'b=2&a=3';
        $raw = '/two';
        self::assertSame('a=3&b=2', $request->getQueryString());
        self::assertSame('/one?q=0', $request->getRequestUri());
        self::assertSame('/two', $request->server->get('REQUEST_URI'));
    }

    public function testIisConsumesItsMarkerAndUnencodedUrlOnce()
    {
        $request = new Request(server: [
            'IIS_WasUrlRewritten' => '1',
            'REQUEST_URI' => '/ignored',
            'UNENCODED_URL' => '/Site/Front.php/item',
            'SCRIPT_FILENAME' => '/root/site/front.php',
            'SCRIPT_NAME' => '/site/front.php',
        ]);
        self::assertSame('/Site/Front.php', $request->getBaseUrl());
        self::assertSame('/item', $request->getPathInfo());
        self::assertSame('/Site/Front.php/item', $request->server->get('REQUEST_URI'));
        self::assertFalse($request->server->has('IIS_WasUrlRewritten'));
        self::assertFalse($request->server->has('UNENCODED_URL'));
    }

    public function testServerOverrideAndLazyInitialization()
    {
        $bag = new class extends ServerBag {
            public function get(string $key, mixed $default = null): mixed
            {
                return 'QUERY_STRING' === $key ? 'foo=a+b' : parent::get($key, $default);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $bag);
        self::assertSame('foo=a%20b', $request->getQueryString());

        $calls = 0;
        $server = (new ReflectionClass(ServerBag::class))->newLazyGhost(static function (ServerBag $bag) use (&$calls): void {
            ++$calls;
            $bag->__construct(['REQUEST_URI' => '/foo#bar', 'QUERY_STRING' => 'z=1&b=2']);
        });
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('/foo', $request->getPathInfo());
        self::assertSame('b=2&z=1', $request->getQueryString());
        self::assertSame(1, $calls);
    }

    public function testCachedRelativeUrlsKeepBrowserGuards()
    {
        $request = new Request(server: ['REQUEST_URI' => '/a/b/index']);
        self::assertSame('/a/b/index', $request->getPathInfo());
        self::assertSame('', $request->getRelativeUriForPath('/a/b/index'));
        self::assertSame('./a:b', $request->getRelativeUriForPath('/a/b/a:b'));
        self::assertSame('.//host', $request->getRelativeUriForPath('/a/b//host'));
        self::assertSame("./\0host", $request->getRelativeUriForPath("/a/b/\0host"));
        self::assertSame('../file', $request->getRelativeUriForPath('/a/file'));
        self::assertSame('../outside', $request->getRelativeUriForPath('../outside'));
    }
}
