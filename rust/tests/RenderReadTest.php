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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class RenderReadTest extends TestCase
{
    private const SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index?q=1#fragment', 'SERVER_PROTOCOL' => 'HTTP/1.1'];

    #[DataProvider('provideHeaders')]
    public function testHeaderRenderingPreservesWidthAndInputOrder(array $fields, string $expected)
    {
        $headers = new HeaderBag($fields);
        $before = $headers->all();
        self::assertSame($expected, (string) $headers);
        self::assertSame($before, $headers->all());
        self::assertSame($expected, (string) $headers);
        self::assertSame($expected, extension_loaded('symfony_rust') ? symfony_rust_render_text($headers, 'headers') : (string) $headers);
    }

    public static function provideHeaders(): iterable
    {
        yield [[], ''];
        yield [['X_FOO' => 'ab'], "X-Foo: ab\r\n"];
        yield [['AB' => null], "Ab: \r\n"];
        yield [['Ab' => []], ''];
        yield [['B' => '2', 'AA' => '1'], "Aa: 1\r\nB:  2\r\n"];
        yield [['X' => ['a', 'b', null], 'YY' => []], "X:  a\r\nX:  b\r\nX:  \r\n"];
        yield [['X' => 'value', 'Empty' => []], "X:     value\r\n"];
        yield [['foo--bar' => "\0\xff\r\n"], "Foo--Bar: \0\xff\r\n\r\n"];
        yield [['FoO_BaR' => ['a', 'b'], 'foo-bar' => ['c']], "Foo-Bar: c\r\n"];
        yield [['X-A' => ["one\0", "\xff"], 'AB' => "\t"], "Ab:  \t\r\nX-A: one\0\r\nX-A: \xff\r\n"];
    }

    #[DataProvider('provideCookies')]
    public function testInitialAndCachedRendersUseTheLiveBags(array $cookies, string $wire)
    {
        $request = new Request(cookies: $cookies, server: self::SERVER, content: "\0body\xff");
        $expected = "GET /index?q=1 HTTP/1.1\r\n".$wire."\r\n\0body\xff";
        self::assertSame('/index?q=1#fragment', $request->server->get('REQUEST_URI'));
        self::assertSame($expected, (string) $request);
        self::assertSame('/index?q=1', $request->server->get('REQUEST_URI'));
        self::assertSame($expected, (string) $request);
        self::assertSame($expected, extension_loaded('symfony_rust') ? symfony_rust_render_text($request, 'request') : (string) $request);
        $request->server->set('SERVER_PROTOCOL', 'HTTP/2.0');
        $request->headers->set('X-New', ['a', 'b']);
        $request->cookies->replace(['changed' => 'yes']);
        self::assertSame("GET /index?q=1 HTTP/2.0\r\nX-New: a\r\nX-New: b\r\nCookie: changed=yes\r\n\r\n\0body\xff", (string) $request);
    }

    public static function provideCookies(): iterable
    {
        yield [[], ''];
        yield [['key' => 'a + b'], "Cookie: key=a + b\r\n"];
        yield [['p' => true, 'q' => false, 'r' => null], "Cookie: p=1; q=; r=\r\n"];
        yield [[0 => 10, 1 => 'x'], "Cookie: 0=10; 1=x\r\n"];
        yield [[-2 => -1, 's' => 'y'], "Cookie: -2=-1; s=y\r\n"];
        yield [['empty' => []], "Cookie: \r\n"];
        yield [['empty' => [null], 'ok' => 'z'], "Cookie: ; ok=z\r\n"];
        yield [['x' => ['a b', false, null, true]], "Cookie: x%5B0%5D=a%20b; x%5B1%5D=0; x%5B3%5D=1\r\n"];
        yield [['a b' => ['c' => ['+' => '/~']]], "Cookie: a%20b%5Bc%5D%5B%2B%5D=%2F~\r\n"];
        yield [["a\0b" => ["x\xff" => "\xff="]], "Cookie: a%00b%5Bx%FF%5D=%FF%3D\r\n"];
        yield [['x' => ['a' => [null], 'b' => 0, 'c' => []]], "Cookie: x%5Bb%5D=0\r\n"];
        yield [['a.b' => [-3 => '-._~']], "Cookie: a.b%5B-3%5D=-._~\r\n"];
        yield [[3 => ['0' => 'a'], 'k' => ['v' => 12]], "Cookie: 3%5B0%5D=a; k%5Bv%5D=12\r\n"];
    }

    public function testListHeaderReindexesDeletedKeysWithoutMovingItsCursor()
    {
        $list = ['first', 'second', 'removed'];
        next($list);
        $bag = new HeaderBag(['A' => $list]);
        self::assertSame(1, key($bag->all('a')));
        unset($list[2]);
        $row = (new HeaderBag(['B' => $list]))->all('b');
        $row[] = 'new';
        self::assertSame(['first', 'second', 'new'], $row);
        self::assertSame(1, key($list));
    }

    public function testResponseCookiesRemainVisibleAndSorted()
    {
        $bag = new ResponseHeaderBag(['Date' => 'Sun, 06 Nov 1994 08:49:37 GMT']);
        $before = (string) $bag;
        $bag->setCookie(new Cookie('foo', 'bar'));
        self::assertStringContainsString('Set-Cookie:', (string) $bag);
        self::assertStringContainsString('foo=bar', (string) $bag);
        $bag->removeCookie('foo');
        self::assertSame($before, (string) $bag);
    }

    public function testComplexCookiesReadTheStreamOnlyOnce()
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'snapshot');
        $calls = new class implements Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return 'object';
            }
        };
        try {
            $request = new Request(cookies: ['value' => $calls], server: self::SERVER, content: $stream);
            self::assertSame("GET /index?q=1 HTTP/1.1\r\nCookie: value=object\r\n\r\nsnapshot", (string) $request);
            self::assertSame(1, $calls->calls);
            self::assertSame(8, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testFirstRenderDoesNotConsumeTheMethodOrUriBeforeCookieConversion()
    {
        $request = new Request(server: self::SERVER, content: 'first');
        $request->cookies->set('key', new class($request) implements Stringable {
            public function __construct(private Request $request)
            {
            }

            public function __toString(): string
            {
                $this->request->setMethod('PATCH');
                $this->request->server->set('REQUEST_URI', '/changed');
                $this->request->cookies->remove('key');

                return 'old';
            }
        });
        self::assertSame("PATCH /changed HTTP/1.1\r\nCookie: key=old\r\n\r\nfirst", (string) $request);
        self::assertSame("PATCH /changed HTTP/1.1\r\n\r\nfirst", (string) $request);
    }

    public function testHeaderOverrideCanChangeTheOriginalBodyAfterItsSnapshot()
    {
        $request = new Request(server: self::SERVER, content: 'before');
        $headers = new class($request) extends HeaderBag {
            public function __construct(private Request $request)
            {
                parent::__construct();
            }

            public function all(?string $key = null): array
            {
                (new ReflectionProperty(Request::class, 'content'))->setValue($this->request, 'after');

                return ['x' => ['1']];
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertStringEndsWith("X: 1\r\n\r\nbefore", (string) $request);
        self::assertStringEndsWith("X: 1\r\n\r\nafter", (string) $request);
    }

    #[DataProvider('provideFormats')]
    public function testRouteFormatCachesOnlyAssignedValues(mixed $value, ?string $format)
    {
        $request = new Request(attributes: ['_format' => $value]);
        self::assertSame($format, $request->getRequestFormat(null));
        $request->attributes->set('_format', 'xml');
        self::assertSame($format ?? 'xml', $request->getRequestFormat());
        $request->setRequestFormat(null);
        self::assertSame('xml', $request->getRequestFormat());
    }

    public static function provideFormats(): iterable
    {
        yield [null, null];
        yield ['json', 'json'];
        yield ['', ''];
        yield ['0', '0'];
        yield [42, '42'];
        yield [false, ''];
    }

    public function testOverriddenAttributeReaderRunsOnce()
    {
        $request = new Request();
        $attributes = new class extends ParameterBag {
            public int $calls = 0;

            public function get(string $key, mixed $default = null): mixed
            {
                ++$this->calls;

                return 'rss';
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $attributes);
        self::assertSame('rss', $request->getRequestFormat());
        self::assertSame('rss', $request->getRequestFormat());
        self::assertSame(1, $attributes->calls);
    }

    public function testLocaleAssignmentKeepsReferencesAndExplicitPrecedence()
    {
        $saved = class_exists(Locale::class, false) ? Locale::getDefault() : null;
        try {
            $request = new Request();
            $request->setDefaultLocale('fr_CA');
            self::assertSame('fr_CA', $request->getLocale());
            $request->setLocale('it_IT');
            $request->setDefaultLocale('de_DE');
            self::assertSame('it_IT', $request->getLocale());
            self::assertSame('de_DE', $request->getDefaultLocale());
            $alias = 'es_ES';
            $bind = Closure::bind(static function (Request $request, string &$alias): void {
                $request->defaultLocale = &$alias;
            }, null, Request::class);
            $bind($request, $alias);
            $request->setDefaultLocale('en_US');
            self::assertSame('en_US', $alias);
            self::assertSame('it_IT', $request->getLocale());
        } finally {
            if (null !== $saved) {
                Locale::setDefault($saved);
            }
        }
    }
}
