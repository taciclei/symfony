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
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteStaticConflictTest extends TestCase
{
    public static function collections(): iterable
    {
        yield 'disjoint' => [new Route('/items/{id}'), '/news', false];
        yield 'same prefix' => [new Route('/items/{id}'), '/items/new', true];
        yield 'numeric requirement' => [new Route('/items/{id}', requirements: ['id' => '\d+']), '/items/new', false];
        yield 'matching requirement' => [new Route('/items/{id}', requirements: ['id' => '\d+']), '/items/12', true];
        yield 'root prefix' => [new Route('/{name}'), '/news', true];
        yield 'root only' => [new Route('/{name}'), '/', false];
        yield 'trailing slash' => [new Route('/items/{id}/'), '/items/new/', true];
        yield 'slash variant' => [new Route('/items/{id}/'), '/items/new', true, 'static'];
        yield 'optional' => [new Route('/items/{id}', ['id' => null]), '/items', true];
        yield 'host rejects' => [new Route('/items/{id}', host: 'shop.test'), '/items/new', false];
        yield 'host accepts' => [new Route('/items/{id}', host: '{name}.test'), '/items/new', true];
        yield 'methods' => [new Route('/items/{id}', methods: ['POST']), '/items/new', true, 'static'];
        yield 'unicode' => [new Route('/café/{id}', options: ['utf8' => true]), '/café/thé', true];
        yield 'binary' => [new Route("/\xff/{id}"), "/\xff/new", true];
        yield 'shorter URL' => [new Route('/items/new/{id}'), '/items', false];
        yield 'first candidate' => [new Route('/items/{id}'), '/items/new', true, 'dynamic', 0];
        yield 'second candidate' => [new Route('/items/{id}'), '/items/new', true, 'dynamic', 1];
        yield 'before threshold' => [new Route('/items/{id}'), '/items/new', true, 'dynamic', 6, 7];
        yield 'at threshold' => [new Route('/items/{id}'), '/items/new', true, 'dynamic', 7, 8];
        yield 'last candidate' => [new Route('/items/{id}'), '/items/new', true, 'dynamic', 23];
    }

    #[DataProvider('collections')]
    public function testGroupingAndMatch(Route $dynamic, string $url, bool $conflicts, ?string $expected = null, int $position = 12, int $count = 24)
    {
        $routes = new RouteCollection();
        for ($i = 0; $i < $count; ++$i) {
            if ($position === $i) {
                $routes->add('dynamic', $dynamic);
            } else {
                $routes->add('prefix_'.$i, new Route('/prefix_'.$i.'/{id}'));
            }
        }
        $routes->add('static', new Route($url, options: $dynamic->getOptions(), host: 'app.test'));

        $dumper = new CompiledUrlMatcherDumper($routes);
        [$staticRoutes, $dynamicRoutes] = (new ReflectionMethod($dumper, 'groupStaticRoutes'))->invoke($dumper, $routes);
        self::assertSame($conflicts, null !== $dynamicRoutes->get('static'));
        self::assertSame(!$conflicts, isset($staticRoutes[rtrim($url, '/') ?: '/']['static']));

        $context = new RequestContext(host: 'app.test');
        $matcher = new CompiledUrlMatcher($dumper->getCompiledRoutes(), $context);
        $result = $matcher->match($url);
        self::assertSame($expected ?? ($conflicts ? 'dynamic' : 'static'), $result['_route']);
        // Compiled matchers put the host captures before the path captures.
        $attributes = (new UrlMatcher($routes, $context))->match($url);
        $host = isset($attributes['name']) ? ['name' => $attributes['name']] : [];
        self::assertSame(['_route' => $result['_route']] + $host + $attributes, $result);
    }

    public function testRejectedPrefixDoesNotHideTheNextConflict()
    {
        $routes = new RouteCollection();
        for ($i = 0; $i < 16; ++$i) {
            $routes->add('prefix_'.$i, new Route('/other_'.$i.'/{id}'));
        }
        $routes->add('number', new Route('/news/{id}', requirements: ['id' => '\d+']));
        $routes->add('name', new Route('/news/{slug}'));
        $routes->add('static', new Route('/news/latest'));

        $dumper = new CompiledUrlMatcherDumper($routes);
        $context = new RequestContext();
        self::assertSame('name', (new CompiledUrlMatcher($dumper->getCompiledRoutes(), $context))->match('/news/latest')['_route']);
        $routes->add('static', $routes->get('static'), 1);
        self::assertSame('static', (new CompiledUrlMatcher($dumper->getCompiledRoutes(), $context))->match('/news/latest')['_route']);
    }
}
