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
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponseReadTest extends TestCase
{
    private const DATE = 'Sun, 06 Nov 1994 08:49:37 GMT';

    #[DataProvider('provideCodes')]
    public function testPredicatesUseTheLiveStatus(int $code)
    {
        $response = new Response('body', 200, ['Location' => '0']);
        $response->setStatusCode($code);
        self::assertSame($code, $response->getStatusCode());
        self::assertFalse($response->isInvalid());
        self::assertSame($code < 200, $response->isInformational());
        self::assertSame($code >= 200 && $code < 300, $response->isSuccessful());
        self::assertSame($code >= 300 && $code < 400, $response->isRedirection());
        self::assertSame($code >= 400 && $code < 500, $response->isClientError());
        self::assertSame($code >= 500, $response->isServerError());
        self::assertSame(200 === $code, $response->isOk());
        self::assertSame(403 === $code, $response->isForbidden());
        self::assertSame(404 === $code, $response->isNotFound());
        self::assertSame(in_array($code, [204, 304], true), $response->isEmpty());
        self::assertSame(in_array($code, [201, 301, 302, 303, 307, 308], true), $response->isRedirect('0e1'));
        self::assertFalse($response->isRedirect('another'));
    }

    public static function provideCodes(): iterable
    {
        foreach ([100, 199, 200, 201, 204, 205, 299, 300, 301, 302, 303, 304, 307, 308, 399, 400, 403, 404, 499, 500, 599] as $code) {
            yield (string) $code => [$code];
        }
    }

    public function testStatusTextsCanChangeBetweenConstructionAndMutation()
    {
        $original = Response::$statusTexts;
        try {
            Response::$statusTexts[201] = "first\0reason";
            $response = new Response("a\0b", 201);
            self::assertStringStartsWith("HTTP/1.0 201 first\0reason\r\n", (string) $response);
            Response::$statusTexts[201] = 'updated';
            self::assertStringStartsWith("HTTP/1.0 201 updated\r\n", (string) $response->setStatusCode(201));
            unset(Response::$statusTexts[201]);
            self::assertStringStartsWith("HTTP/1.0 201 unknown status\r\n", (string) $response->setStatusCode(201));
            self::assertStringStartsWith("HTTP/1.0 201 \r\n", (string) $response->setStatusCode(201, ''));
            self::assertStringEndsWith("\r\n\r\na\0b", (string) $response);
        } finally {
            Response::$statusTexts = $original;
        }
    }

    public function testReferencedStatusTableReadsTheCodeAfterAssignment()
    {
        $response = new Response();
        $original = Response::$statusTexts;
        try {
            $bind = Closure::bind(static function () use ($response) {
                Response::$statusTexts[201] = &$response->statusCode;
            }, null, Response::class);
            $bind();
            self::assertStringStartsWith("HTTP/1.0 201 201\r\n", (string) $response->setStatusCode(201));
            Response::$statusTexts[201] = 503;
            self::assertTrue($response->isServerError());
        } finally {
            Response::$statusTexts = $original;
        }
    }

    #[DataProvider('provideCacheFields')]
    public function testComputedAndMutableDirectives(array $extra, string $expected, ?int $age)
    {
        $response = new Response('', 200, ['Date' => self::DATE] + $extra);
        $bag = $response->headers;
        self::assertSame($expected, $bag->get('Cache-Control'));
        self::assertSame($age, $response->getMaxAge());
        self::assertSame(str_contains($expected, 'private'), $bag->hasCacheControlDirective('private'));
        $bag->addCacheControlDirective('s-maxage', '77');
        self::assertSame(77, $response->getMaxAge());
        $bag->remove('Cache-Control');
        self::assertFalse($bag->hasCacheControlDirective('s-maxage'));
    }

    public static function provideCacheFields(): iterable
    {
        yield 'default' => [[], 'no-cache, private', null];
        yield 'validator' => [['Last_Modified' => self::DATE], 'private, must-revalidate', null];
        yield 'sorted' => [['Cache-Control' => 'Private, Max-Age=007'], 'max-age=007, private', 7];
        yield 'implicit private' => [['Cache-Control' => 'max-age=60, immutable'], 'immutable, max-age=60, private', 60];
        yield 'shared' => [['Cache-Control' => 's-maxage=13, max-age=18'], 'max-age=18, s-maxage=13', 13];
        yield 'last spelling' => [['Cache-Control' => 'max-age=9, MAX-AGE=11, public'], 'max-age=11, public', 11];
        yield 'two fields' => [['Cache-Control' => 'public', 'cache_control' => 'max-age=3'], 'max-age=3, private', 3];
        yield 'quoted' => [['Cache-Control' => 'max-age="72"'], 'max-age=72, private', 72];
        yield 'flag' => [['Cache-Control' => 'max-age'], 'max-age, private', 1];
    }

    public function testComputedFieldsKeepTheirPositionAndLastSpelling()
    {
        $bag = new ResponseHeaderBag(['Date' => self::DATE, 'ETag' => '"1"', 'X_Test' => ['a', 'b'], 'x-test' => ['c', null], 'Expires' => self::DATE]);
        $expected = ['Date' => [self::DATE], 'ETag' => ['"1"'], 'Cache-Control' => ['private, must-revalidate'], 'x-test' => ['c', null], 'Expires' => [self::DATE]];
        self::assertSame($expected, $bag->allPreserveCase());
        self::assertSame($expected, $bag->allPreserveCaseWithoutCookies());
        $bag->__construct(['X-Later' => 'value']);
        self::assertSame($expected + ['X-Later' => ['value']], $bag->allPreserveCase());
    }

    public function testReferencesAndSparseRowsKeepArrayValuesSemantics()
    {
        $item = 'before';
        $row = ['x', 'y'];
        $headers = new ResponseHeaderBag(['Date' => self::DATE, 'X-Refs' => [2 => &$item, 7 => 'last'], 'X-Values' => &$row]);
        $row = ['changed'];
        $item = 'after';
        self::assertSame(['after', 'last'], $headers->all('x-refs'));
        self::assertSame(['x', 'y'], $headers->all('x-values'));
        self::assertSame(['after', 'last'], $headers->allPreserveCase()['X-Refs']);
    }

    public function testSessionCookiesAreSortedAsOneFieldAndReReadAfterMutation()
    {
        $response = new Response("a\0b", 200, ['Date' => self::DATE, 'Z' => 'z', 'A' => 'a']);
        $first = new Cookie('a b', "x+\0\xff");
        $response->headers->setCookie($first);
        $response->headers->setCookie(new Cookie('raw', 'a+b', 0, '/x', 'test.example', true, false, true, null, true));
        $line = "Set-Cookie:    a%20b=x%2B%00%FF; path=/; httponly; samesite=lax\r\n";
        $second = "Set-Cookie:    raw=a+b; path=/x; domain=test.example; secure; partitioned\r\n";
        $headers = "A:             a\r\nCache-Control: no-cache, private\r\nDate:          ".self::DATE."\r\n".$line.$second."Z:             z\r\n";
        self::assertSame($headers, (string) $response->headers);
        self::assertSame("HTTP/1.0 200 OK\r\n".$headers."\r\na\0b", (string) $response);
        $first->setSecureDefault(true);
        self::assertStringContainsString('path=/; secure; httponly', (string) $response);
        $response->headers->removeCookie('a b');
        self::assertStringNotContainsString('a%20b=', (string) $response);
        self::assertStringContainsString($second, (string) $response);
    }

    public function testCookieConversionCanChangeContentBeforeTheFinalRead()
    {
        $response = new Response('before', 200, ['Date' => self::DATE]);
        $cookie = new class('id', 'v') extends Cookie {
            public Response $owner;

            public function __toString(): string
            {
                $this->owner->setContent('after');

                return 'changed';
            }
        };
        $cookie->owner = $response;
        $response->headers->setCookie($cookie);
        $text = (string) $response;
        self::assertStringContainsString("Set-Cookie:    changed\r\n", $text);
        self::assertStringEndsWith("\r\n\r\nafter", $text);
    }

    #[DataProvider('providePreparation')]
    public function testPreparationUsesTheCurrentMethodAndProtocol(string $method, string $protocol, string $type, string $final)
    {
        $request = Request::create('https://api.test/path', $method, server: ['SERVER_PROTOCOL' => $protocol]);
        $response = new Response('hello', 200, ['Content-Type' => $type, 'Content-Length' => '5']);
        self::assertSame($response, $response->prepare($request));
        self::assertSame('HEAD' === $method ? '' : 'hello', $response->getContent());
        self::assertSame('5', $response->headers->get('Content-Length'));
        self::assertSame($final, $response->headers->get('Content-Type'));
        self::assertSame('HTTP/1.0' === $protocol ? '1.0' : '1.1', $response->getProtocolVersion());
        $request->server->set('REQUEST_METHOD', 'DELETE');
        self::assertSame($method, $request->getMethod());
    }

    public static function providePreparation(): iterable
    {
        yield ['GET', 'HTTP/1.1', 'application/json', 'application/json'];
        yield ['GET', 'HTTP/2', 'TEXT/PLAIN; CHARSET=ascii', 'TEXT/PLAIN; CHARSET=ascii'];
        yield ['POST', 'HTTP/1.1', 'text/plain', 'text/plain; charset=utf-8'];
        yield ['HEAD', 'HTTP/1.1', 'application/json', 'application/json'];
        yield ['GET', 'HTTP/1.0', 'application/json', 'application/json'];
    }

    public function testPreparationStillReadsAnUnsetCharset()
    {
        $response = new Response('body', 200, ['Content-Type' => 'application/json']);
        Closure::bind(static function () use ($response) {
            unset($response->charset);
        }, null, Response::class)();
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Response::$charset must not be accessed before initialization');
        $response->prepare(Request::create('/'));
    }

    public function testJsonContentTypeFollowsTheLiveHeaderBag()
    {
        $response = new JsonResponse(['id' => 42]);
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        $response->headers->set('Content-Type', 'application/problem+json');
        $response->setData(['error' => true]);
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $response->setCallback('cb');
        self::assertSame('/**/cb({"error":true});', $response->getContent());
        $response->setCallback(null);
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame('{"error":true}', $response->getContent());
    }
}
