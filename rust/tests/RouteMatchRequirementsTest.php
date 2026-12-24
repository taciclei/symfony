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
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteMatchRequirementsTest extends TestCase
{
    public static function candidates(): iterable
    {
        yield 'root' => ['/', '/', '', [], 'GET', 'first'];
        yield 'host' => ['/p', '/p', 'shop.test', [], 'GET', 'first'];
        yield 'wrong host' => ['/p', '/p', 'other.test', [], 'GET', 'next'];
        yield 'host capture' => ['/p/{id}', '/p/42', '{tenant}.test', ['GET'], 'HEAD', 'first'];
        yield 'unrestricted' => ['/p/{id}', '/p/42', '', [], 'PURGE', 'first'];
        yield 'head via get' => ['/p/{id}', '/p/42', '', ['GET'], 'HEAD', 'first'];
        yield 'head only' => ['/p/{id}', '/p/42', '', ['HEAD'], 'GET', 'next'];
        yield 'custom' => ['/p/{id}', '/p/42', '', ['POST', 'PURGE'], 'PURGE', 'first'];
        yield 'method mismatch' => ['/p', '/p', '', ['PUT'], 'POST', 'next'];
        yield 'missing slash' => ['/p/', '/p', '', [], 'GET', 'next'];
        yield 'extra slash' => ['/p', '/p/', '', [], 'GET', 'next'];
        yield 'empty capture' => ['/p/{id}', '/p', '', ['GET'], 'GET', 'first'];
    }

    #[DataProvider('candidates')]
    public function testCandidates(string $pattern, string $path, string $host, array $methods, string $method, string $expected)
    {
        $routes = new RouteCollection();
        $routes->add('first', new Route($pattern, ['id' => 7], host: $host, methods: $methods));
        $routes->add('next', new Route($path));
        $context = new RequestContext(method: $method, host: 'shop.test');
        $matcher = new UrlMatcher($routes, $context);
        $trace = new TraceableUrlMatcher($routes, $context);
        for ($i = 0; $i < 3; ++$i) {
            $result = $matcher->match($path);
            self::assertSame($expected, $result['_route']);
            self::assertSame($result, $trace->match($path));
            $steps = $trace->getTraces($path);
            self::assertCount('first' === $expected ? 1 : 2, $steps);
            self::assertSame($expected, end($steps)['name']);
            self::assertSame(TraceableUrlMatcher::ROUTE_MATCHES, end($steps)['level']);
            self::assertSame('Route matches!', end($steps)['log']);
            if ('{tenant}.test' === $host) {
                self::assertSame('shop', $result['tenant']);
                self::assertSame('42', $result['id']);
            }
        }
    }

    public function testMutatedMethodsAndOrderedRejections()
    {
        $routes = new RouteCollection();
        $routes->add('first', $first = new Route('/', methods: ['GET']));
        $routes->add('second', new Route('/', methods: ['POST', 'GET']));
        $context = new RequestContext();
        foreach ([new UrlMatcher($routes, $context), new TraceableUrlMatcher($routes, $context)] as $matcher) {
            $context->setMethod('GET');
            $first->setMethods(['GET']);
            self::assertSame('first', $matcher->match('/')['_route']);
            $first->setMethods(['PUT', 'POST']);
            self::assertSame('second', $matcher->match('/')['_route']);
            $context->setMethod('DELETE');
            try {
                $matcher->match('/');
                self::fail('An unsupported method was accepted.');
            } catch (MethodNotAllowedException $e) {
                self::assertSame([0 => 'PUT', 1 => 'POST', 3 => 'GET'], $e->getAllowedMethods());
            }
            $context->setMethod('HEAD');
            self::assertSame('second', $matcher->match('/')['_route']);
        }
    }

    public function testSchemeAndConditionChanges()
    {
        $routes = new RouteCollection();
        $routes->add('first', $route = new Route('/p/{id}'));
        $routes->add('next', new Route('/p/{id}'));
        $context = new RequestContext();
        $matcher = new UrlMatcher($routes, $context);
        $trace = new TraceableUrlMatcher($routes, $context);
        foreach ([
            ['', [], 'first'],
            ['', ['https'], 'next'],
            ['false', [], 'next'],
            ['params["id"] == "42"', [], 'first'],
            ['', [], 'first'],
        ] as [$condition, $schemes, $expected]) {
            $route->setCondition($condition)->setSchemes($schemes);
            self::assertSame($expected, $matcher->match('/p/42')['_route']);
            $steps = $trace->getTraces('/p/42');
            self::assertSame($expected, end($steps)['name']);
            self::assertCount('first' === $expected ? 1 : 2, $steps);
        }
    }

    public function testOverriddenRequirementReceivesEachMatch()
    {
        $routes = new RouteCollection();
        $routes->add('first', new Route('/p/{id}'));
        $routes->add('next', new Route('/p/{id}'));
        $context = new RequestContext();
        $ordinary = new UrlMatcher($routes, $context);
        $matcher = new class($routes, $context) extends UrlMatcher {
            public array $calls = [];

            protected function handleRouteRequirements(string $pathinfo, string $name, Route $route, array $routeParameters): array
            {
                $this->calls[] = [$pathinfo, $name, $routeParameters['id']];

                return 'first' === $name ? [self::REQUIREMENT_MISMATCH, null] : [self::REQUIREMENT_MATCH, ['id' => 'changed']];
            }
        };
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('first', $ordinary->match('/p/42')['_route']);
            $matcher->calls = [];
            self::assertSame(['id' => 'changed', '_route' => 'next'], $matcher->match('/p/42'));
            self::assertSame([['/p/42', 'first', '42'], ['/p/42', 'next', '42']], $matcher->calls);
        }
    }

    public function testRouteGettersStayObservable()
    {
        $routes = new RouteCollection();
        $routes->add('entry', $route = new class('/') extends Route {
            public array $calls = [];

            public function getCondition(): string
            {
                $this->calls[] = 'condition';

                return '';
            }

            public function getSchemes(): array
            {
                $this->calls[] = 'schemes';

                return [];
            }
        });
        $matcher = new UrlMatcher($routes, new RequestContext());
        $matcher->match('/');
        $route->calls = [];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('entry', $matcher->match('/')['_route']);
        }
        self::assertSame(['condition', 'schemes', 'condition', 'schemes', 'condition', 'schemes'], $route->calls);
    }
}
