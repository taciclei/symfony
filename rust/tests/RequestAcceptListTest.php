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
use Symfony\Component\HttpFoundation\Request;

final class RequestAcceptListTest extends TestCase
{
    #[DataProvider('provideFields')]
    public function testCanonicalListsAreCachedByValue(string $raw, array $expected)
    {
        $request = new Request(server: [
            'HTTP_ACCEPT' => $raw,
            'HTTP_ACCEPT_CHARSET' => $raw,
            'HTTP_ACCEPT_ENCODING' => $raw,
        ]);
        foreach (['getAcceptableContentTypes' => 'Accept', 'getCharsets' => 'Accept-Charset', 'getEncodings' => 'Accept-Encoding'] as $method => $header) {
            $first = $request->$method();
            self::assertSame($expected, $first);
            $first[] = 'extra';
            unset($first[0]);
            $request->headers->set($header, 'changed');
            self::assertSame($expected, $request->$method());
        }
        $request->initialize(server: ['HTTP_ACCEPT' => 'new']);
        self::assertSame(['new'], $request->getAcceptableContentTypes());
        self::assertSame([], $request->getCharsets());
        self::assertSame([], $request->getEncodings());
    }

    public static function provideFields(): iterable
    {
        yield 'duplicate moves to last position' => ['a,b,c,a,b', ['c', 'a', 'b']];
        yield 'replacement quality' => ['a;q=1,b;q=0.8,c;q=0.5,a;q=0.5', ['b', 'c', 'a']];
        yield 'numeric keys' => ['0,01,1,0,01', ['1', '0', '01']];
        yield 'quoted delimiters' => ['text/plain;Z="a,b;c=d";A=last;q=0.5, text/html', ['text/html', 'text/plain;a=last;z="a,b;c=d"']];
        yield 'escaped delimiters' => ['text/plain;note="one\",two"', ['text/plain;note="one\",two"']];
        yield 'unnecessary quotes' => ['a;X="token";y=""', ['a;x=token;y=']];
        yield 'parameter collision' => ['a;Z=1;a=2, b, a;A=2;z=1', ['b', 'a;a=2;z=1']];
        yield 'repeated attributes' => ['a;X=one;x=two;Q=1;q=0,b', ['b', 'a;x=two']];
        yield 'whitespace' => [" text/plain ; q = \"0.7\" ,\ttext/html;q=0.700 ", ['text/plain', 'text/html']];
        yield 'flag needs PHP coercion' => ['text/plain;flag, text/html', ['text/plain;flag=1', 'text/html']];
        yield 'PHP attribute ordering' => ['text/plain;10=z;2=x', ['text/plain;2=x;10=z']];
        yield 'nonstandard quality' => ['a;q=.5001,b;q=0.5002', ['b', 'a']];
        yield 'raw bytes' => ["a\xff, b, a\xff", ['b', "a\xff"]];

        foreach ([31, 32, 33, 128, 129] as $count) {
            $items = array_map(static fn ($n) => 'type/'.$n, range(1, $count));
            yield 'list of '.$count => [implode(', ', [...$items, $items[0]]), [...array_slice($items, 1), $items[0]]];
        }
    }

    public function testLanguageAndPreferenceShareTheDuplicateRule()
    {
        $request = new Request(server: ['HTTPS' => 'on', 'HTTP_ACCEPT_LANGUAGE' => 'fr-CA, en, fr-CA, en-US', 'HTTP_PREFER' => 'safe, other, safe;q=0']);
        self::assertSame(['en', 'fr_CA', 'en_US'], $request->getLanguages());
        self::assertTrue($request->preferSafeContent());
    }

    public function testOverriddenReaderGetsOneCall()
    {
        $request = new Request();
        $headers = new class extends HeaderBag {
            public array $reads = [];

            public function get(string $key, ?string $default = null): ?string
            {
                $this->reads[] = $key;

                return 'text/plain;note="a,b", text/html, text/plain;note="a,b"';
            }
        };
        new ReflectionProperty(Request::class, 'headers')->setRawValue($request, $headers);
        $expected = ['text/html', 'text/plain;note="a,b"'];
        self::assertSame($expected, $request->getAcceptableContentTypes());
        self::assertSame($expected, $request->getAcceptableContentTypes());
        self::assertSame(['Accept'], $headers->reads);
    }
}
