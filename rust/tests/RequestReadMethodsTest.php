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
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;

final class RequestReadMethodsTest extends TestCase
{
    public function testIntendedAndRealMethodsStayIndependentAcrossReentry()
    {
        $request = new Request(server: ['REQUEST_METHOD' => 'post', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'patch']);
        self::assertSame('POST', $request->getRealMethod());
        self::assertTrue($request->isMethod(method: 'pAtCh'));
        $request->server->set('REQUEST_METHOD', 'get');
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('GET', $request->getRealMethod());
        $argument = new class($request) implements Stringable {
            public function __construct(private Request $request)
            {
            }

            public function __toString(): string
            {
                $this->request->setMethod('query');

                return 'Query';
            }
        };
        self::assertTrue($request->isMethod($argument));
        self::assertTrue($request->isMethodSafe());
        self::assertTrue($request->isMethodIdempotent());
        self::assertTrue($request->isMethodCacheable());
    }

    public function testIntendedMethodReferencesFollowTheLiveField()
    {
        $request = new class extends Request {
            public function bind(?string &$value): void
            {
                $this->method = &$value;
            }
        };
        $method = 'GET';
        $request->bind($method);
        self::assertTrue($request->isMethodCacheable());
        $method = "P\0\xFF";
        self::assertTrue($request->isMethod("p\0\xFF"));
        self::assertFalse($request->isMethodIdempotent());
        $request->setMethod('purge');
        self::assertNull($method);
        self::assertTrue($request->isMethodIdempotent());
        self::assertSame('PURGE', $method);
    }

    public function testPredicatesCallOverriddenGetterEvenWithAPopulatedParentCache()
    {
        $request = new class extends Request {
            public int $calls = 0;
            private string $current;

            public function &getMethod(): string
            {
                $this->current = ['get', 'OPTIONS', 'PATCH', 'HEAD'][$this->calls++];

                return $this->current;
            }
        };
        $base = new ReflectionMethod(Request::class, 'getMethod');
        self::assertSame('GET', $base->invoke($request));
        self::assertFalse($request->isMethod('get'));
        self::assertTrue($request->isMethodSafe());
        self::assertFalse($request->isMethodIdempotent());
        self::assertTrue($request->isMethodCacheable());
        self::assertSame(4, $request->calls);
        self::assertSame('GET', $base->invoke($request));
    }

    public function testSwitchingClassesDoesNotBypassMethodHooks()
    {
        $inherited = new class([], [], [], [], [], ['REQUEST_METHOD' => 'post', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'put']) extends Request {};
        $hooked = new class extends Request {
            public int $reads = 0;
            protected ?string $method = null {
                get {
                    ++$this->reads;

                    return 'PATCH';
                }
            }
        };
        self::assertSame('PUT', $inherited->getMethod());
        self::assertTrue($inherited->isMethodIdempotent());
        self::assertFalse($hooked->isMethodIdempotent());
        self::assertSame(2, $hooked->reads);
        self::assertTrue($inherited->isMethod('put'));
        $inherited->setMethod('get');
        self::assertSame('GET', $inherited->getMethod());
        self::assertTrue($inherited->isMethodCacheable());
        self::assertSame('PATCH', $hooked->getMethod());
        self::assertSame(4, $hooked->reads);
    }

    public function testRejectedOverrideLeavesPostPublishedForTheNextPredicate()
    {
        $request = new Request(server: ['REQUEST_METHOD' => 'post', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'bad token']);
        try {
            $request->isMethodSafe();
            self::fail('An invalid method was accepted.');
        } catch (SuspiciousOperationException $e) {
            self::assertSame('Invalid HTTP method override.', $e->getMessage());
        }
        self::assertTrue($request->isMethod('post'));
        self::assertFalse($request->isMethodCacheable());
    }

    public function testPathPreparationCanSuspendAndReplaceTheFieldBeforeReturning()
    {
        $request = new class extends Request {
            public int $calls = 0;

            protected function preparePathInfo(): string
            {
                ++$this->calls;

                return Fiber::suspend('preparing');
            }

            public function replace(): void
            {
                $this->pathInfo = '/intermediate';
            }
        };
        $fiber = new Fiber($request->getPathInfo(...));
        self::assertSame('preparing', $fiber->start());
        $request->replace();
        self::assertSame('/intermediate', $request->getPathInfo());
        $fiber->resume('/complete');
        self::assertSame('/complete', $fiber->getReturn());
        self::assertSame('/complete', $request->getPathInfo());
        self::assertSame(1, $request->calls);
    }

    public function testReferencesAreDereferencedOnEveryReadAndArraysKeepCopyOnWrite()
    {
        $request = new class extends Request {
            public function bind(?string &$uri, ?array &$languages, ?array &$types): void
            {
                $this->requestUri = &$uri;
                $this->languages = &$languages;
                $this->acceptableContentTypes = &$types;
            }
        };
        $uri = '';
        $languages = [];
        $types = ['application/xml'];
        $request->bind($uri, $languages, $types);
        self::assertSame('', $request->getRequestUri());
        self::assertSame([], $request->getLanguages());
        $copy = $request->getAcceptableContentTypes();
        $copy[] = 'text/plain';
        self::assertSame(['application/xml'], $types);
        $languages = [2 => 'fr'];
        $uri = "/\0\xFF";
        $types = null;
        $request->headers->set('Accept', 'text/html');
        self::assertSame([2 => 'fr'], $request->getLanguages());
        self::assertSame($uri, $request->getRequestUri());
        self::assertSame(['text/html'], $request->getAcceptableContentTypes());
        self::assertSame(['text/html'], $types);
    }

    public function testNullFromASecondHookReadNamesThePublicGetter()
    {
        $request = new class extends Request {
            public int $reads = 0;
            protected ?array $languages = null {
                get => 1 === ++$this->reads ? ['en'] : null;
            }
        };
        try {
            $request->getLanguages();
            self::fail('A null return value was accepted.');
        } catch (TypeError $e) {
            self::assertSame(Request::class.'::getLanguages(): Return value must be of type array, null returned', $e->getMessage());
        }
        self::assertSame(2, $request->reads);
    }

    public function testHooksKeepAssignmentResultSeparateFromStoredValue()
    {
        $request = new class extends Request {
            public int $writes = 0;
            protected ?string $basePath = null {
                set {
                    ++$this->writes;
                    $this->basePath = null === $value ? null : $value.'/stored';
                }
            }

            protected function prepareBasePath(): string
            {
                return '/computed';
            }
        };
        $before = $request->writes;
        self::assertSame('/computed', $request->getBasePath());
        self::assertSame('/computed/stored', $request->getBasePath());
        self::assertSame($before + 1, $request->writes);
    }

    public function testReinitializationClearsEveryCacheOnALazyProxy()
    {
        $request = (new ReflectionClass(Request::class))->newLazyProxy(static fn () => new Request(server: [
            'REQUEST_URI' => '/first?x=1',
            'HTTP_ACCEPT_CHARSET' => 'utf-8',
            'HTTP_ACCEPT_ENCODING' => 'br, gzip;q=0.5',
            'HTTP_ACCEPT_LANGUAGE' => 'fr-ca',
            'HTTP_ACCEPT' => 'text/plain',
        ]));
        self::assertSame(['br', 'gzip'], $request->getEncodings());
        self::assertSame(['utf-8'], $request->getCharsets());
        self::assertSame(['fr_CA'], $request->getLanguages());
        self::assertSame(['text/plain'], $request->getAcceptableContentTypes());
        self::assertSame('/first', $request->getPathInfo());
        self::assertSame('/first?x=1', $request->getRequestUri());
        self::assertSame('GET', $request->getMethod());
        $request->initialize(server: ['REQUEST_METHOD' => 'put', 'REQUEST_URI' => '/second']);
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/second', $request->getPathInfo());
        self::assertSame('/second', $request->getRequestUri());
        self::assertSame([], $request->getLanguages());
        self::assertSame([], $request->getAcceptableContentTypes());
        self::assertSame([], $request->getCharsets());
        self::assertSame([], $request->getEncodings());
    }
}
