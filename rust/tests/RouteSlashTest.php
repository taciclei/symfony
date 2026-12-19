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
use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcher;
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteSlashTest extends TestCase
{
    #[DataProvider('paths')]
    public function testMatchingAndTracing(string $pattern, string $path, array $params)
    {
        $routes = new RouteCollection();
        $routes->add('test', new Route($pattern));
        $expected = $params + ['_route' => 'test'];
        $context = new RequestContext();
        $debug = new TraceableUrlMatcher($routes, $context);
        foreach ([new UrlMatcher($routes, $context), $debug] as $matcher) {
            self::assertSame($expected, $matcher->match($path));
            self::assertSame($expected, $matcher->match($path));
        }
        $traces = $debug->getTraces($path);
        self::assertSame(TraceableUrlMatcher::ROUTE_MATCHES, $traces[0]['level']);
        self::assertSame('test', $traces[0]['name']);
    }

    public static function paths(): iterable
    {
        yield ['/', '', []];
        yield ['/', '/', []];
        yield ['/one', '/one', []];
        yield ['/one/', '/one/', []];
        yield ['/$value', '/%24value', []];
        yield ['/item/{id}', '/item/12', ['id' => '12']];
        yield ['/item/{id}/', '/item/12/', ['id' => '12']];
        yield ['/{id}.{ext}', '/résumé.json', ['id' => 'résumé', 'ext' => 'json']];
        yield ['/a/{id}/b', '/a/%00/b', ['id' => "\0"]];
        yield ['/a/{id}/b/', '/a/%ff/b/', ['id' => "\xff"]];
    }

    #[DataProvider('redirects')]
    public function testOnlySafeRequestsRedirect(string $method, string $pattern, string $requested, string $canonical)
    {
        $routes = new RouteCollection();
        $routes->add('test', new Route($pattern));
        $matcher = new class($routes, new RequestContext('', $method)) extends RedirectableUrlMatcher {
            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                return ['target' => $path, 'name' => $route];
            }
        };
        $debug = new TraceableUrlMatcher($routes, $matcher->getContext());
        self::assertSame(TraceableUrlMatcher::ROUTE_DOES_NOT_MATCH, $debug->getTraces($requested)[0]['level']);
        self::assertSame('test', $matcher->match($canonical)['_route']);
        if ('POST' === $method) {
            $this->expectException(ResourceNotFoundException::class);
        }
        $result = $matcher->match($requested);
        self::assertSame($canonical, $result['target']);
        self::assertSame('test', $result['name']);
    }

    public static function redirects(): iterable
    {
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            yield [$method, '/one/', '/one', '/one/'];
            yield [$method, '/one', '/one/', '/one'];
            yield [$method, '/item/{id}/', '/item/34', '/item/34/'];
            yield [$method, '/item/{id}', '/item/34/', '/item/34'];
        }
    }

    public function testCatchAllKeepsMultipleSlashesAndMethodLists()
    {
        $routes = new RouteCollection();
        $routes->add('specific', new Route('/item/{id}/'));
        $routes->add('other', new Route('/{path}', [], ['path' => '.*'], [], '', [], ['POST', 'PATCH']));
        $matcher = new UrlMatcher($routes, $context = new RequestContext());
        try {
            $matcher->match('/item/5//');
            self::fail('Expected another method.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['POST', 'PATCH'], $e->getAllowedMethods());
        }
        $context->setMethod('PATCH');
        self::assertSame(['path' => 'item/5//', '_route' => 'other'], $matcher->match('/item/5//'));
    }

    public function testChangingCompilerOutputAndCustomModifiers()
    {
        $compiled = new class('', '', [], []) extends CompiledRoute {
            public string $expression = '';
            public int $calls = 0;

            public function getRegex(): string
            {
                ++$this->calls;

                return $this->expression;
            }
        };
        $route = new class('/') extends Route {
            public CompiledRoute $compiledRoute;

            public function compile(): CompiledRoute
            {
                return $this->compiledRoute;
            }
        };
        $route->compiledRoute = $compiled;
        $routes = new RouteCollection();
        $routes->add('custom', $route);
        $matcher = new UrlMatcher($routes, new RequestContext());
        foreach (['~^/ABC$~iD' => '/abc', '#^/[$]usd/$#D' => '/$usd/', '~^/rows/$~D' => '/rows/'] as $regex => $path) {
            $compiled->expression = $regex;
            self::assertSame(['_route' => 'custom'], $matcher->match($path));
        }
        self::assertSame(3, $compiled->calls);
    }
}
