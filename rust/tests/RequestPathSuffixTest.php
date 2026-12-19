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
use Symfony\Component\HttpFoundation\Request;

final class RequestPathSuffixTest extends TestCase
{
    public function testTheStaticSuffixReaderKeepsThePublicContract()
    {
        $method = new ReflectionMethod(Request::class, 'getStructuredSuffixFormat');
        self::assertTrue($method->isStatic());
        self::assertTrue($method->isPublic());
        self::assertFalse($method->isFinal());
        self::assertSame(Request::class, $method->getDeclaringClass()->getName());
        self::assertSame((new ReflectionMethod(Request::class, 'getPreferredFormat'))->isInternal(), $method->isInternal());
        self::assertSame(1, $method->getNumberOfRequiredParameters());
        self::assertSame('mimeType', $method->getParameters()[0]->getName());
        self::assertSame('?string', (string) $method->getParameters()[0]->getType());
        self::assertSame('?string', (string) $method->getReturnType());
        $number = 123;
        self::assertNull($method->invokeArgs(null, ['mimeType' => &$number]));
        self::assertSame(123, $number);
        self::assertSame('json', Request::getStructuredSuffixFormat('application/x+json', 'ignored'));
    }

    public function testClosuresKeepTheParentMapAndBinaryInput()
    {
        $child = new class extends Request {
            public const STRUCTURED_SUFFIX_FORMATS = ['xml' => 'child'];

            public static function getStructuredSuffixFormat(?string $mimeType): ?string
            {
                return 'parent:'.parent::getStructuredSuffixFormat($mimeType);
            }
        };
        $read = Request::getStructuredSuffixFormat(...);
        $reflect = (new ReflectionMethod(Request::class, 'getStructuredSuffixFormat'))->getClosure();
        foreach ([null, '', '0', 'application/', 'application/json+', 'image/x+xml', 'application/x+JSON', "application/x+json\0", "application/x+\xff"] as $mime) {
            self::assertNull($read(mimeType: $mime));
            self::assertNull($reflect($mime));
        }
        self::assertSame('xml', $read("\0 \tapplication/\xff+json+xml\v; ignored+json"));
        self::assertSame('parent:xml', $child::getStructuredSuffixFormat('application/format+xml'));
        self::assertSame('json', $reflect(mimeType: 'application/vnd.api+json'));
    }

    public function testStringConversionCanReenterAndThrow()
    {
        $value = new class implements Stringable {
            public ?Throwable $failure = null;
            public array $results = [];

            public function __toString(): string
            {
                $this->results[] = Request::getStructuredSuffixFormat('application/other+xml');
                if ($this->failure) {
                    throw $this->failure;
                }

                return 'application/a+json';
            }
        };
        self::assertSame('json', Request::getStructuredSuffixFormat($value));
        $value->failure = new LogicException('Failed conversion.');
        try {
            Request::getStructuredSuffixFormat($value);
            self::fail('Expected the original exception.');
        } catch (LogicException $exception) {
            self::assertSame($value->failure, $exception);
        }
        self::assertSame(['xml', 'xml'], $value->results);
    }

    public function testFullAndSlicedPathsKeepTheirOriginalBytes()
    {
        foreach (['/other', '/en/product/42', "/a\0b\xff", '/0', '/%3F%2F', '/'.str_repeat('long/', 2048)] as $path) {
            foreach (['', '?key=foo?bar'] as $query) {
                $uri = $path.$query;
                $request = new Request(server: ['REQUEST_URI' => $uri]);
                $original = $request->getPathInfo();
                self::assertSame($path, $original);
                self::assertSame($uri, $request->getRequestUri());
                $request->initialize(server: ['REQUEST_URI' => '/next']);
                self::assertSame('/next', $request->getPathInfo());
                self::assertSame($path, $original);
            }
        }
    }

    public function testRelativePathsApplyTheBaseOffsetAfterTheImplicitSlash()
    {
        foreach ([
            ['dir/file?x', '', '/dir/file'],
            ['dir/file?x', '/', '/dir/file'],
            ['dir/file?x', '/dir', '/file'],
            ['dir/file?x', '/dir/', '/file'],
            ['a?x', '/longer', '/'],
            ['?x', '', '/'],
            ['', '', '/'],
        ] as [$uri, $base, $expected]) {
            $request = new class($uri, $base) extends Request {
                public function __construct(private string $uri, private string $base)
                {
                    parent::__construct();
                }

                public function getRequestUri(): string
                {
                    return $this->uri;
                }

                protected function prepareBaseUrl(): string
                {
                    return $this->base;
                }
            };
            self::assertSame($expected, $request->getPathInfo());
        }
    }

    public function testAlternatingPathsReadTheirLiveReferences()
    {
        $left = new Request(server: ['REQUEST_URI' => '/left?query=1']);
        $right = new Request(server: ['REQUEST_URI' => '/right']);
        $path = '/original';
        $base = '/app';
        $uri = '/original?query=1';
        Closure::bind(static function () use ($left, &$path, &$base, &$uri) {
            $left->pathInfo = &$path;
            $left->basePath = &$base;
            $left->requestUri = &$uri;
        }, null, Request::class)();
        $read = (new ReflectionMethod(Request::class, 'getPathInfo'))->getClosure($left);
        $another = $right->getPathInfo(...);
        foreach (['', '0', "/a\0\xff", '/%2f/é', str_repeat('/a', 256)] as $value) {
            $old = $path;
            $snapshot = $read();
            $path = $value;
            $base = $value.'/dir';
            $uri = $value.'?next=/a';
            self::assertSame('/right', $another());
            self::assertSame($value, $read());
            self::assertSame($base, $left->getBasePath());
            self::assertSame($uri, $left->getRequestUri());
            self::assertSame($old, $snapshot);
        }
    }

    public function testReflectedPredicatesReadTheOverriddenMethod()
    {
        $request = new class extends Request {
            public array $methods = ['POST', 'GET', 'DELETE', 'GET'];

            public function getMethod(): string
            {
                return array_shift($this->methods);
            }
        };
        $test = (new ReflectionMethod(Request::class, 'isMethod'))->getClosure($request);
        self::assertTrue($test(method: 'post'));
        self::assertTrue(($request->isMethodSafe(...))());
        self::assertTrue(($request->isMethodIdempotent(...))());
        self::assertTrue(($request->isMethodCacheable(...))());
        self::assertSame([], $request->methods);
    }

    public function testUnrelatedMethodsCannotTriggerTheInternalReaders()
    {
        $child = new class extends Request {
            public function inspect(): array
            {
                if (extension_loaded('symfony_rust')) {
                    $readers = [symfony_rust_request_string(...), symfony_rust_request_list(...), symfony_rust_request_predicate(...)];
                    $results = [symfony_rust_suffix_resolve('application/a+xml')];
                    foreach ($readers as $read) {
                        try {
                            $results[] = $read();
                        } catch (Error $error) {
                            if ('Expected a request reader.' !== $error->getMessage()) {
                                throw $error;
                            }
                        }
                    }

                    return $results;
                }

                return [null];
            }
        };
        self::assertSame([null], $child->inspect());
        self::assertTrue($child->isMethod('GET'));
        self::assertSame('json', $child::getStructuredSuffixFormat('application/a+json'));
        self::assertSame([null], $child->inspect());
    }
}
