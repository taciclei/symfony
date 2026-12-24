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
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\Dumper\StaticPrefixCollection;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteCommonPrefixTest extends TestCase
{
    public static function prefixes(): iterable
    {
        yield 'siblings' => ['/blog/one', '/blog/two', '/blog/'];
        yield 'nested' => ['/a/b', '/a/b/c', '/a/b'];
        yield 'binary' => ["/a\0b", "/a\0c", "/a\0"];
        yield 'escape' => ['/x\.a', '/x\+b', '/x'];
        yield 'escaped parentheses' => ['/x\(ab\)c', '/x\(ab\)d', '/x\(ab\)'];
        yield 'terminal escape' => ['/x\\', '/x\+a', '/x'];
        yield 'utf8' => ['/café', '/cafè', '/caf'];
        yield 'astral' => ['/a🌍', '/a🌎', '/a'];
        yield 'unclosed' => ['/x(a', '/x(ab)', '/x'];
        yield 'nested groups' => ['/x((ab))c', '/x((ab))d', '/x((ab))'];
        yield 'fixed' => ['/x(ab)/a', '/x(ab)/b', '/x(ab)/'];
        yield 'possessive' => ['/x([^/]++)/a', '/x([^/]++)/b', '/x([^/]++)/'];
        yield 'optional' => ['/x([^/]++)?/a', '/x([^/]++)/b', '/x'];
        yield 'variable' => ['/x(a+)/a', '/x(a+)/b', '/x'];
    }

    #[DataProvider('prefixes')]
    public function testGroupedPrefixAndRouteOrder(string $left, string $right, string $expected)
    {
        for ($i = 0; $i < 3; ++$i) {
            $tree = new StaticPrefixCollection();
            $first = new Route('/first');
            $second = new Route('/second');
            $tree->addRoute($left, ['first', $first]);
            $tree->addRoute($right, ['second', $second]);
            self::assertCount(1, $tree->getRoutes());
            self::assertSame($expected, $tree->getRoutes()[0]->getPrefix());
            self::assertSame(['first' => $first, 'second' => $second], $tree->populateCollection(new RouteCollection())->all());
        }
    }

    public function testUnrestrictedRouteKeepsItsPosition()
    {
        $tree = new StaticPrefixCollection();
        foreach (['/a/one', '/(.*)', '/a/two'] as $name => $prefix) {
            $tree->addRoute($prefix, ['route'.$name, new Route('/path'.$name)]);
        }
        self::assertCount(3, $tree->getRoutes());
        self::assertSame(['route0', 'route1', 'route2'], array_keys($tree->populateCollection(new RouteCollection())->all()));
    }

    public function testHostAndMethodConstraintsSurviveGrouping()
    {
        $routes = new RouteCollection();
        $routes->add('edit', new Route('/news/{slug}/edit', [], [], [], '{region}.example.org', [], ['POST']));
        $routes->add('show', new Route('/news/{slug}', [], [], [], '{region}.example.org', [], ['GET']));
        $routes->add('archive', new Route('/news/archive', [], [], [], 'archive.example.com', [], ['GET']));
        $context = new RequestContext();
        $data = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();

        foreach ([new UrlMatcher($routes, $context), new CompiledUrlMatcher($data, $context)] as $matcher) {
            $context->setHost('fr.example.org');
            $context->setMethod('GET');
            self::assertSame('show', $matcher->match('/news/archive')['_route']);
            try {
                $matcher->match('/news/old/edit');
                self::fail('A GET request cannot edit the item.');
            } catch (MethodNotAllowedException $e) {
                self::assertSame(['POST'], $e->getAllowedMethods());
            }
            $context->setMethod('POST');
            self::assertSame('edit', $matcher->match('/news/old/edit')['_route']);
            $context->setHost('archive.example.com');
            $context->setMethod('GET');
            self::assertSame('archive', $matcher->match('/news/archive')['_route']);
            try {
                $matcher->match('/news/other');
                self::fail('The archive host has no dynamic route.');
            } catch (ResourceNotFoundException $e) {
                self::assertStringContainsString('/news/other', $e->getMessage());
            }
        }
    }

    public function testCompiledMatcherPreservesPrecedence()
    {
        $routes = new RouteCollection();
        $routes->add('news', new Route('/news/{slug}'));
        $routes->add('archive', new Route('/news/archive'));
        $routes->add('item', new Route('/news/{slug}/item/{id}'));
        $routes->add('blog', new Route('/blog/{slug}'));
        $dump = (new CompiledUrlMatcherDumper($routes))->dump();
        self::assertSame($dump, (new CompiledUrlMatcherDumper($routes))->dump());
        $context = new RequestContext();
        $matcher = new UrlMatcher($routes, $context);
        $compiled = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        foreach ([
            '/news/archive' => ['news', ['slug' => 'archive']],
            '/news/foo/item/123' => ['item', ['slug' => 'foo', 'id' => '123']],
            '/blog/bar' => ['blog', ['slug' => 'bar']],
        ] as $path => [$name, $params]) {
            self::assertSame($params + ['_route' => $name], $matcher->match($path));
            self::assertSame(['_route' => $name] + $params, $compiled->match($path));
        }
    }
}
