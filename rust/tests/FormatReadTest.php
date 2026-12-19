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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;

final class FormatReadTest extends TestCase
{
    private ?array $original;

    protected function setUp(): void
    {
        $this->original = (new ReflectionProperty(Request::class, 'formats'))->getValue();
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, $this->original);
    }

    public function testLiveAliasesRetainReferencesAndExactMatches()
    {
        $request = new Request(server: ['CONTENT_TYPE' => 'application/vendor; v=1']);
        $field = 'application/vendor';
        $alias = ['application/exact', &$field];
        $formats = [
            'first' => ['application/vendor'],
            'exact' => ['application/vendor; v=1'],
            'last' => &$alias,
            "bin\xff" => ["text/ab\0c"],
        ];
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, $formats);
        self::assertSame('exact', $request->getContentTypeFormat());
        self::assertSame('last', $request->getFormat(" \tapplication/vendor\0; v=2"));
        self::assertSame("bin\xff", $request->getFormat("text/ab\0c"));
        self::assertSame('application/exact', $request->getMimeType('last'));
        $copy = Request::getMimeTypes('last');
        $copy[0] = 'text/replaced';
        self::assertSame('application/exact', $request->getMimeType('last'));
        $copy[1] = 'text/linked';
        self::assertSame('text/linked', $field);
        self::assertSame('first', $request->getFormat('application/vendor'));
        $alias = ['application/vendor; v=1'];
        self::assertSame('last', $request->getContentTypeFormat());
        $request->setFormat('exact', 'text/other');
        self::assertSame('last', $request->getContentTypeFormat());
    }

    public function testNumericKeysAndSparseRowsKeepPhpOffsetRules()
    {
        $request = new Request();
        $request->setFormat('7', 'text/seven');
        $request->setFormat('07', 'text/leading');
        $request->setFormat('-2', 'text/negative');
        $request->setFormat('empty', []);
        $request->setFormat('sparse', [5 => 'text/five', 0 => 'text/zero']);
        self::assertSame('text/seven', $request->getMimeType('7'));
        self::assertSame(['text/leading'], $request::getMimeTypes('07'));
        self::assertSame('text/negative', $request->getMimeType('-2'));
        self::assertSame('7', $request->getFormat('text/seven'));
        self::assertSame('sparse', $request->getFormat('text/five'));
        self::assertSame('text/zero', $request->getMimeType('sparse'));
        $warnings = [];
        set_error_handler(static function (int $number, string $message) use (&$warnings): bool {
            $warnings[] = [$number, $message];

            return true;
        });
        try {
            self::assertNull($request->getMimeType('empty'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Undefined array key 0']], $warnings);
    }

    public function testRequestAndPreferenceSlotsAreIndependent()
    {
        $request = new Request(attributes: ['_format' => 'xml'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame('xml', $request->getPreferredFormat());
        self::assertNull((new ReflectionProperty(Request::class, 'acceptableContentTypes'))->getValue($request));
        $request->attributes->set('_format', 'pdf');
        self::assertSame('xml', $request->getRequestFormat());
        $request->setRequestFormat('problem');
        self::assertSame('xml', $request->getPreferredFormat());
        self::assertSame('problem', $request->getRequestFormat());
        $request->initialize(server: ['HTTP_ACCEPT' => 'application/vnd.api+json']);
        self::assertSame(['application/vnd.api+json'], $request->getAcceptableContentTypes());
        self::assertSame('xml', $request->getPreferredFormat());
        self::assertNull($request->getRequestFormat(null));
        self::assertSame('xml', $request->getPreferredFormat('html'));
    }

    public function testAcceptMissDoesNotCacheTheDefaultOrARegistrySnapshot()
    {
        $request = new Request(server: ['HTTP_ACCEPT' => 'image/custom, image/other;q=0.3']);
        self::assertSame(['image/custom', 'image/other'], $request->getAcceptableContentTypes());
        self::assertSame('default', $request->getPreferredFormat('default'));
        self::assertNull($request->getPreferredFormat(null));
        $request->setFormat('second', 'image/other');
        $clone = clone $request;
        self::assertSame('second', $request->getPreferredFormat());
        $request->setFormat('first', 'image/custom');
        self::assertSame('first', $clone->getPreferredFormat());
        self::assertSame('second', $request->getPreferredFormat());
        $request->headers->set('Accept', 'text/xml');
        self::assertSame(['image/custom', 'image/other'], $request->getAcceptableContentTypes());
    }

    public function testFallbackKeepsPartialWritesAndTypedReferences()
    {
        $request = new Request();
        $state = null;
        Closure::bind(static function () use ($request, &$state): void {
            $request->preferredFormat = &$state;
            $request->acceptableContentTypes = ['application/json', new stdClass()];
        }, null, Request::class)();
        self::assertSame('json', $request->getPreferredFormat());
        self::assertSame('json', $state);
        $state = 'external';
        self::assertSame('external', $request->getPreferredFormat());
        $state = '0';
        self::assertSame('json', $request->getPreferredFormat());
        self::assertSame('json', $state);
        $state = null;
        $request->setRequestFormat('');
        (new ReflectionProperty(Request::class, 'acceptableContentTypes'))->setValue($request, ['unknown', new stdClass()]);
        try {
            $request->getPreferredFormat();
            self::fail('An invalid media type must fail.');
        } catch (TypeError $error) {
            self::assertStringContainsString('getFormat()', $error->getMessage());
        }
        self::assertNull($state);
    }

    public function testVirtualAttributeReaderRetainsSideEffects()
    {
        $request = new Request();
        $attributes = new class extends ParameterBag {
            public int $calls = 0;

            public function get(string $key, mixed $default = null): mixed
            {
                ++$this->calls;

                return '_format' === $key ? 'jsonld' : $default;
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $attributes);
        self::assertSame('jsonld', $request->getPreferredFormat());
        self::assertSame('jsonld', $request->getRequestFormat());
        self::assertSame(1, $attributes->calls);
    }

    #[DataProvider('provideAcceptValues')]
    public function testHeaderOrderAndCacheIsolation(string $header, array $expected)
    {
        $request = new Request(server: ['HTTP_ACCEPT' => $header]);
        self::assertSame($expected, $request->getAcceptableContentTypes());
        $request->headers->set('Accept', 'text/html');
        self::assertSame($expected, $request->getAcceptableContentTypes());
        $request->initialize(server: ['HTTP_ACCEPT' => 'text/html']);
        self::assertSame(['text/html'], $request->getAcceptableContentTypes());
    }

    public static function provideAcceptValues(): iterable
    {
        yield 'equal weights' => ['*/*;q=0, image/*;q=0.998, text/xml;q=0.998, text/html', ['text/html', 'image/*', 'text/xml', '*/*']];
        yield 'spacing' => [" text/xml\t;\tq=0.1 , \ttext/html;q=1.000 ", ['text/html', 'text/xml']];
        yield 'last duplicate' => ['image/png, text/plain;q=0.5, image/png;q=0.1', ['text/plain', 'image/png']];
        yield 'quoted' => ['text/plain;note="a,b";q=0.2, text/html', ['text/html', 'text/plain;note="a,b"']];
        yield 'numeric keys' => ['01, 0, 7', ['01', '0', '7']];
        yield 'empty' => ['', []];
        yield 'long range' => [str_repeat('a', 1025), [str_repeat('a', 1025)]];
        yield 'many ranges' => [implode(',', range(0, 32)), array_map('strval', range(0, 32))];
    }

    public function testCharsetAndEncodingListsUseTheirOwnHeaders()
    {
        $request = new Request(server: ['HTTP_ACCEPT_CHARSET' => 'us-ascii;q=0.4, utf-8', 'HTTP_ACCEPT_ENCODING' => 'br, zstd, gzip;q=0']);
        self::assertSame(['utf-8', 'us-ascii'], $request->getCharsets());
        self::assertSame(['br', 'zstd', 'gzip'], $request->getEncodings());
        self::assertSame([], $request->getAcceptableContentTypes());
    }

    public function testLazyHeaderBagInitializesForTheObservedField()
    {
        $request = new Request();
        $calls = 0;
        $lazy = (new ReflectionClass(HeaderBag::class))->newLazyGhost(static function (HeaderBag $headers) use (&$calls): void {
            ++$calls;
            $headers->set('Accept', 'application/problem+json');
        });
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $lazy);
        self::assertSame('problem', $request->getPreferredFormat());
        self::assertSame('problem', $request->getPreferredFormat());
        self::assertSame(1, $calls);
    }
}
