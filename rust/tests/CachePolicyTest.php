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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class CachePolicyTest extends TestCase
{
    private const DATE = 'Sun, 06 Nov 1994 08:49:37 GMT';

    #[DataProvider('provideLifetimes')]
    public function testAgeAndLifetime(string $control, string $age, ?int $seconds)
    {
        $response = new Response('', 200, ['Cache-Control' => $control, 'Age' => $age]);
        self::assertSame((int) $age, $response->getAge());
        self::assertSame($seconds, $response->getTtl());
        self::assertSame($seconds > 0, $response->isFresh());
        self::assertSame($seconds > 0, $response->isCacheable());
        $response->headers->set('Age', '92');
        self::assertFalse($response->isFresh());
    }

    public static function provideLifetimes(): iterable
    {
        yield ['public', '3', null];
        yield ['max-age=20, public', '7', 13];
        yield ['s-maxage=13, max-age=20', '7', 6];
        yield ['max-age=7, public', '7', 0];
        yield ['max-age=3, public', '-2', 5];
        yield ['max-age=+18, public', '2', 16];
        yield ['max-age=10, public', '1e1', 0];
        yield ['max-age=10, public', '2 seconds', 8];
        yield ['max-age, public', '0', 1];
        yield ['private=0, max-age=007', '0005', 2];
        yield ['public, max-age=4', '9223372036854775807', 0];
    }

    #[DataProvider('provideCodes')]
    public function testCacheableStatusAndLiveValidators(int $code, bool $expected)
    {
        $response = new Response('body', $code, ['Cache-Control' => 'public', 'ETag' => '"v1"']);
        self::assertSame($expected, $response->isCacheable());
        self::assertTrue($response->isValidateable());
        self::assertFalse($response->mustRevalidate());
        $response->headers->addCacheControlDirective('proxy-revalidate');
        self::assertTrue($response->mustRevalidate());
        $response->headers->addCacheControlDirective('no-store', '0');
        self::assertFalse($response->isCacheable());
        $response->headers->remove('ETag');
        self::assertFalse($response->isValidateable());
        self::assertSame($response, $response->setImmutable());
        self::assertTrue($response->isImmutable());
        self::assertFalse($response->setImmutable(false)->isImmutable());
    }

    public static function provideCodes(): iterable
    {
        foreach ([200, 203, 300, 301, 302, 308, 404, 410] as $code) {
            yield [$code, true];
        }
        foreach ([201, 204, 206, 304, 307, 400, 500] as $code) {
            yield [$code, false];
        }
    }

    public function testImplicitPrivacyDoesNotBecomeAnExplicitDirective()
    {
        $response = new Response('body', 200, ['Date' => self::DATE]);
        $response->setMaxAge(10);
        self::assertSame('max-age=10, private', $response->headers->get('Cache-Control'));
        $headers = $response->headers;
        $clone = clone $response;
        $snapshot = $headers->all();
        $headers->addCacheControlDirective('s-maxage', '15');
        self::assertSame($headers, $response->headers);
        self::assertSame('max-age=10, s-maxage=15', $headers->get('Cache-Control'));
        self::assertFalse($headers->hasCacheControlDirective('private'));
        self::assertSame($snapshot, $clone->headers->all());
        self::assertTrue($clone->headers->hasCacheControlDirective('private'));
        $headers->removeCacheControlDirective('s-maxage');
        $headers->removeCacheControlDirective('max-age');
        self::assertSame('no-cache, private', $headers->get('Cache-Control'));
        self::assertTrue($headers->hasCacheControlDirective('no-cache'));
        self::assertSame('public', $response->setPublic()->headers->get('Cache-Control'));
    }

    public function testOptionOrderAndCanonicalHeaderNames()
    {
        $response = new JsonResponse(['id' => 1], 200, ['Date' => self::DATE, 'eTAG' => 'old']);
        $copy = clone $response;
        self::assertSame($response, $response->setCache([
            'private' => true, 'public' => true, 's_maxage' => 12, 'max_age' => 6,
            'stale_if_error' => 0, 'immutable' => true, 'no_transform' => false,
            'etag' => "v\xff\0", 'stale_while_revalidate' => -5,
        ]));
        self::assertSame('immutable, max-age=6, private, s-maxage=12, stale-if-error=0, stale-while-revalidate=-5', $response->headers->get('Cache-Control'));
        self::assertSame(12, $response->getMaxAge());
        self::assertSame("\"v\xff\0\"", $response->getEtag());
        self::assertSame(['Date', 'ETag', 'Cache-Control', 'Content-Type'], array_keys($response->headers->allPreserveCase()));
        self::assertSame(['Date', 'eTAG', 'Cache-Control', 'Content-Type'], array_keys($copy->headers->allPreserveCase()));
        self::assertSame('old', $copy->getEtag());
        $response->setSharedMaxAge(15)->setEtag('"abc"', true);
        self::assertSame('W/"abc"', $response->getEtag());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
    }

    public function testEscapedControlAndHeaderReferencesKeepWrites()
    {
        $response = new Response('body', 200, ['Cache-Control' => 'public, max-age=9']);
        $references = (fn () => [&$this->cacheControl, &$this->computedCacheControl, &$this->headers['cache-control']])->call($response->headers);
        $response->setPrivate()->setMaxAge(3);
        self::assertSame(['max-age' => '3', 'private' => true], $references[0]);
        self::assertSame($references[0], $references[1]);
        self::assertSame(['max-age=3, private'], $references[2]);
        $references[1]['immutable'] = true;
        self::assertTrue($response->isImmutable());
    }

    public function testCookieStringificationRemainsObservableWhenTestingValidators()
    {
        $cookie = new class('key', 'abc') extends Cookie {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return parent::__toString();
            }
        };
        $response = new Response('', 200, ['Cache-Control' => 'public', 'ETag' => 'v']);
        $response->headers->setCookie($cookie);
        self::assertTrue($response->isCacheable());
        self::assertSame(2, $cookie->calls);
        $response->setPrivate();
        self::assertFalse($response->isCacheable());
        self::assertSame(2, $cookie->calls);
    }

    #[DataProvider('provideTags')]
    public function testConditionalCacheHit(string $method, string $tags, bool $hit)
    {
        $request = Request::create('/', $method, server: ['HTTP_IF_NONE_MATCH' => $tags]);
        $response = new Response('body', 200, [
            'ETag' => 'W/"v1"', 'Content-Length' => '4', 'Last-Modified' => self::DATE, 'X-Id' => 'ok',
            'Content-Type' => 'text/plain', 'Content-MD5' => 'abc', 'Allow' => 'GET',
            'Content-Encoding' => 'identity', 'Content-Language' => 'fr',
        ]);
        $copy = clone $response;
        self::assertSame($hit, $response->isNotModified($request));
        self::assertSame($hit ? 304 : 200, $response->getStatusCode());
        self::assertSame($hit ? '' : 'body', $response->getContent());
        foreach (['Allow', 'Last-Modified', 'Content-Type', 'Content-MD5', 'Content-Length', 'Content-Language', 'Content-Encoding'] as $name) {
            self::assertSame(!$hit, $response->headers->has($name));
            self::assertTrue($copy->headers->has($name));
        }
        self::assertSame('W/"v1"', $response->getEtag());
        self::assertSame('ok', $response->headers->get('X-Id'));
    }

    public static function provideTags(): iterable
    {
        yield ['GET', '"v1"', true];
        yield ['HEAD', 'W/"v1"', true];
        yield ['QUERY', '"x", W/"v1", "y"', true];
        yield ['GET', 'W/*', true];
        yield ['GET', ' "v1"', false];
        yield ['GET', '"v1" ', false];
        yield ['POST', '*', false];
        yield ['GET', '"v2"', false];
        yield ['GET', "W/\"v\xff\",  \"v1\"", true];
        yield ['GET', ', , ,', false];
    }

    public function testVaryKeepsEmptyTokensPerLineAndAppendsToACopy()
    {
        $response = new Response('x', 200, ['Vary' => [",\tOrigin,  Accept ", '', 'X-Id']]);
        $copy = clone $response;
        $response->setVary("Cookie,\vKey", false);
        self::assertSame(['', 'Origin', 'Accept', '', '', 'X-Id', 'Cookie', 'Key'], $response->getVary());
        self::assertSame(['', 'Origin', 'Accept', '', '', 'X-Id'], $copy->getVary());
        $response->setVary([]);
        self::assertSame([], $response->getVary());
    }

    public function testDateConversionPreservesIdentityAndClearsPreviousParserErrors()
    {
        $headers = new HeaderBag(['Date' => 'Tue, 29 Feb 2000 13:15:32 GMT']);
        DateTimeImmutable::createFromFormat('Y', 'bad');
        $date = $headers->getDate('date');
        self::assertFalse(DateTimeImmutable::getLastErrors());
        self::assertSame('GMT', $date->getTimezone()->getName());
        self::assertNotSame($date, $headers->getDate('DATE'));
        $headers->set('Date', 'Wed, 29 Feb 2000 13:15:32 GMT');
        $this->expectException(RuntimeException::class);
        $headers->getDate('date');
    }

    public function testDefaultHtmlDoesNotReplaceAnExplicitFormat()
    {
        $request = Request::create('/');
        $response = new Response('bonjour');
        $response->setCharset('iso-8859-1');
        self::assertSame('text/html; charset=iso-8859-1', $response->prepare($request)->headers->get('Content-Type'));
        $request->attributes->set('_format', 'json');
        self::assertSame('application/json', (new Response('{}'))->prepare($request)->headers->get('Content-Type'));
        self::assertSame('json', $request->getRequestFormat());
    }

    public function testSessionCookieConstructorRetainsPrefixAndAttributeValidation()
    {
        $cookie = new Cookie('id', 'a b', path: '0', domain: 'example.com', sameSite: 'strict');
        self::assertSame('/', $cookie->getPath());
        self::assertSame('strict', $cookie->getSameSite());
        self::assertSame('id=a%20b; path=/; domain=example.com; httponly; samesite=strict', (string) $cookie);
        $this->expectException(InvalidArgumentException::class);
        new Cookie('__Host-id', '1', domain: 'example.com');
    }
}
