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
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteMethodMatchTest extends TestCase
{
    public static function requests(): iterable
    {
        foreach (['/entry', '/entry/{id}'] as $path) {
            yield $path.' unrestricted' => [$path, 'TRACE', [], 'first'];
            yield $path.' HEAD via GET' => [$path, 'HEAD', ['post', 'get'], 'first'];
            yield $path.' explicit HEAD' => [$path, 'HEAD', ['head'], 'first'];
            yield $path.' only HEAD' => [$path, 'GET', ['HEAD'], 'next'];
            yield $path.' custom' => [$path, 'PROPFIND', ['POST', 'propfind'], 'first'];
            yield $path.' other' => [$path, 'PATCH', ['GET', 'HEAD'], 'next'];
        }
    }

    #[DataProvider('requests')]
    public function testSelectionAndTrace(string $path, string $method, array $methods, string $expected)
    {
        $routes = new RouteCollection();
        $routes->add('first', new Route($path, methods: $methods));
        $routes->add('next', new Route($path));
        $context = new RequestContext('', $method);
        $url = str_replace('{id}', '42', $path);
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $trace = new TraceableUrlMatcher($routes, $context);
        foreach ([new UrlMatcher($routes, $context), $trace, new CompiledUrlMatcher($compiled, $context)] as $matcher) {
            self::assertSame($expected, $matcher->match($url)['_route']);
        }

        $traces = $trace->getTraces($url);
        self::assertSame('first' === $expected ? ['first'] : ['first', 'next'], array_column($traces, 'name'));
        self::assertSame(TraceableUrlMatcher::ROUTE_MATCHES, end($traces)['level']);
        if ('next' === $expected) {
            self::assertSame(TraceableUrlMatcher::ROUTE_ALMOST_MATCHES, $traces[0]['level']);
            self::assertSame(sprintf('Method "%s" does not match any of the required methods (%s)', $method, implode(', ', $methods)), $traces[0]['log']);
        }
    }

    public function testAllowOrderAndContextChanges()
    {
        $routes = new RouteCollection();
        $routes->add('plain', new Route('/a', schemes: ['http'], methods: ['DELETE']));
        $routes->add('write', new Route('/a', methods: ['POST', 'PUT']));
        $routes->add('read', new Route('/a', methods: ['PUT', 'GET']));
        $context = new RequestContext('', 'PATCH', 'example.org', 'https');
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        foreach ([new UrlMatcher($routes, $context), new TraceableUrlMatcher($routes, $context), new CompiledUrlMatcher($compiled, $context)] as $matcher) {
            $context->setMethod('PATCH');
            try {
                $matcher->match('/a');
                self::fail('Expected a method mismatch.');
            } catch (MethodNotAllowedException $e) {
                self::assertSame($matcher instanceof CompiledUrlMatcher ? ['POST', 'PUT', 'GET'] : ['POST', 'PUT', 3 => 'GET'], $e->getAllowedMethods());
            }
            $context->setMethod('HEAD');
            self::assertSame('read', $matcher->match('/a')['_route']);
            $context->setMethod('PUT');
            self::assertSame('write', $matcher->match('/a')['_route']);
        }
    }

    public function testOverriddenMethodsKeepKeysReferencesAndStrictComparison()
    {
        $route = new class('/a') extends Route {
            public array $methods;

            public function getMethods(): array
            {
                return $this->methods;
            }
        };
        $routes = new RouteCollection();
        $routes->add('first', $route);
        $routes->add('next', new Route('/a'));
        $context = new RequestContext('', 'HEAD');
        foreach ([new UrlMatcher($routes, $context), new TraceableUrlMatcher($routes, $context)] as $matcher) {
            $method = 'GET';
            $route->methods = [true, &$method];
            self::assertSame('first', $matcher->match('/a')['_route']);
            $method = 'get';
            self::assertSame('next', $matcher->match('/a')['_route']);
            $route->methods = ['custom' => 'HEAD'];
            self::assertSame('first', $matcher->match('/a')['_route']);
            $route->methods = [2 => 'post', 5 => 'get'];
            self::assertSame('next', $matcher->match('/a')['_route']);
        }
    }

    public function testStrictBytesAndUnsupportedLayouts()
    {
        $accepts = extension_loaded('symfony_rust') ? symfony_rust_route_method(...) : static function ($method, $methods): ?bool {
            if (!is_string($method) || !is_array($methods) || !array_is_list($methods)) {
                return null;
            }

            return !$methods || in_array('HEAD' === $method ? 'GET' : $method, $methods, true) || in_array($method, $methods, true);
        };

        self::assertTrue($accepts('HEAD', []));
        self::assertTrue($accepts('HEAD', ['GET']));
        self::assertFalse($accepts('GET', ['HEAD']));
        self::assertTrue($accepts("X\0\xff", ['X', "X\0\xff"]));
        self::assertFalse($accepts("X\0\xff", ['X', "X\0\xfe"]));
        self::assertFalse($accepts('0', [0, false, null, [], new stdClass()]));
        self::assertNull($accepts('GET', ['name' => 'GET']));
        self::assertNull($accepts('GET', [1 => 'GET']));
        self::assertNull($accepts(null, ['GET']));
        self::assertNull($accepts('GET', 'GET'));
    }
}
