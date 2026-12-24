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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class MethodReadTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setAllowedHttpMethodOverride(null);
        (new ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
    }

    public function testTheFirstPredicatePublishesTheIntendedMethodOnly()
    {
        foreach (['isMethod', 'isMethodSafe', 'isMethodIdempotent', 'isMethodCacheable'] as $name) {
            $request = new Request(server: ['REQUEST_METHOD' => 'pOsT', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'query']);
            self::assertTrue($request->$name(...('isMethod' === $name ? ['qUeRy'] : [])));
            $request->headers->set('X_HTTP_METHOD_OVERRIDE', 'patch');
            $request->server->set('REQUEST_METHOD', 'delete');
            self::assertSame('QUERY', $request->getMethod());
            self::assertSame('DELETE', $request->getRealMethod());
            self::assertTrue($request->isMethodCacheable());
            $request->setMethod('post');
            self::assertFalse($request->isMethodIdempotent());
            self::assertSame('PATCH', $request->getMethod());
            self::assertSame('POST', $request->getRealMethod());
        }
    }

    public function testRealMethodReadsLiveStringsWithoutChangingTheInput()
    {
        $raw = 'get';
        $request = new Request(server: ['REQUEST_METHOD' => &$raw]);
        foreach (['pUrGe', '', '0', "x\0\xffy", str_repeat('a', 16), str_repeat('b', 17), str_repeat('éa', 1024)] as $token) {
            $raw = $token;
            self::assertSame(strtoupper($token), $request->getRealMethod());
            self::assertSame($token, $raw);
            $fresh = new Request(server: ['REQUEST_METHOD' => &$raw]);
            self::assertTrue($fresh->isMethod($token));
            self::assertFalse($fresh->isMethod($token.'!'));
            self::assertSame(strtoupper($token), $fresh->getMethod());
            self::assertSame($token, $raw);
        }
        $request->server->remove('REQUEST_METHOD');
        self::assertSame('GET', $request->getRealMethod());
        self::assertTrue($request->isMethodSafe());
    }

    public function testCachedReferencesCanChangeBetweenPredicates()
    {
        $request = new Request();
        $borrow = Closure::bind(static fn &(Request $request) => $request->method, null, Request::class);
        $method = &$borrow($request);
        self::assertTrue($request->isMethod('get'));
        self::assertSame('GET', $method);
        $method = 'get';
        self::assertFalse($request->isMethod('get'));
        self::assertFalse($request->isMethodSafe());
        $method = 'PURGE';
        self::assertTrue($request->isMethodIdempotent());
        self::assertFalse($request->isMethodCacheable());
        $request->setMethod('put');
        self::assertNull($method);
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('PUT', $method);
    }

    public function testPostPolicyAndParameterValuesAreReadAtEachCacheMiss()
    {
        $allowed = 'PUT';
        Request::setAllowedHttpMethodOverride([&$allowed]);
        Request::enableHttpMethodParameterOverride();
        $request = new Request(['_method' => 'put'], ['_method' => 'patch'], server: ['REQUEST_METHOD' => 'post']);
        $request->headers->set('X-HTTP-Method-Override', ['0', 'put']);
        self::assertSame('POST', $request->getMethod());
        $allowed = 'PATCH';
        $request->setMethod('POST');
        self::assertTrue($request->isMethod('patch'));
        $request->request->set('_method', null);
        $allowed = 'PUT';
        $request->setMethod('POST');
        self::assertSame('POST', $request->getMethod());
        $request->request->remove('_method');
        $request->setMethod('POST');
        self::assertSame('PUT', $request->getMethod());
        Request::setAllowedHttpMethodOverride([]);
        $request->setMethod('POST');
        self::assertFalse($request->isMethod('PUT'));
        self::assertSame('POST', $request->getMethod());
    }

    public function testFailedQueryDefaultLeavesPostCachedBeforeTheBodyRead()
    {
        Request::enableHttpMethodParameterOverride();
        $request = new Request(['_method' => ['bad']], ['_method' => 'put'], server: ['REQUEST_METHOD' => 'post']);
        try {
            $request->isMethod('put');
            self::fail('Query defaults must be validated before the body.');
        } catch (BadRequestException $e) {
            self::assertSame('Input value "_method" contains a non-scalar value.', $e->getMessage());
        }
        self::assertSame('POST', $request->getMethod());
        $request->setMethod('post');
        $request->headers->set('X-HTTP-Method-Override', "bad\0");
        try {
            $request->isMethodCacheable();
            self::fail('Invalid overrides must throw.');
        } catch (SuspiciousOperationException $e) {
            self::assertSame('Invalid HTTP method override.', $e->getMessage());
        }
        self::assertSame('POST', $request->getMethod());
    }

    public function testReentrantHeaderReadsObserveTheIntermediatePostOnce()
    {
        $request = new Request(server: ['REQUEST_METHOD' => 'post']);
        $headers = new class($request) extends HeaderBag {
            public array $reads = [];

            public function __construct(private Request $request)
            {
                parent::__construct();
            }

            public function get(string $key, ?string $default = null): ?string
            {
                $this->reads[] = [$key, $this->request->getMethod()];
                Request::setAllowedHttpMethodOverride(['PATCH']);

                return 'put';
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertFalse($request->isMethodIdempotent());
        self::assertSame('POST', $request->getMethod());
        self::assertSame([['X-HTTP-METHOD-OVERRIDE', 'POST']], $headers->reads);
    }

    public function testLazyRequestsAndServersInitializeOnlyWhenRequired()
    {
        $events = [];
        $request = (new ReflectionClass(Request::class))->newLazyGhost(static function (Request $request) use (&$events) {
            $events[] = 'request';
            $request->__construct();
            $server = (new ReflectionClass(ServerBag::class))->newLazyProxy(static function () use (&$events) {
                $events[] = 'server';

                return new ServerBag(['REQUEST_METHOD' => 'options']);
            });
            (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        });
        self::assertSame([], $events);
        self::assertTrue($request->isMethodSafe());
        self::assertSame('OPTIONS', $request->getMethod());
        self::assertSame('OPTIONS', $request->getRealMethod());
        self::assertSame(['request', 'server'], $events);
    }

    public function testNativeReadersRequireConcreteOwnersAndKeepArgumentsPrivate()
    {
        $native = extension_loaded('symfony_rust');
        $request = new class extends Request {
            public function getMethod(): string
            {
                return 'get';
            }
        };
        self::assertFalse($request->isMethod('get'));
        self::assertFalse($request->isMethodCacheable());
        self::assertSame($native, function_exists('symfony_rust_http_method'));
        self::assertSame($native, function_exists('symfony_rust_http_method_test'));
        $real = $native ? symfony_rust_http_method($request, true) : $request->getRealMethod();
        $safe = $native ? symfony_rust_http_method_test($request, 'safe', null) : $request->isMethodSafe();
        self::assertSame($native ? null : 'GET', $real);
        self::assertSame($native ? null : false, $safe);
        foreach (['symfony_rust_http_method' => [0], 'symfony_rust_http_method_test' => [0, 2]] as $name => $indices) {
            $sensitive = [];
            if ($native) {
                foreach ((new ReflectionFunction($name))->getParameters() as $parameter) {
                    if ($parameter->getAttributes(SensitiveParameter::class)) {
                        $sensitive[] = $parameter->getPosition();
                    }
                }
            }
            self::assertSame($native ? $indices : [], $sensitive);
        }
    }
}
