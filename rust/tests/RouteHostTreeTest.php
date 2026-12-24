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

final class RouteHostTreeTest extends TestCase
{
    public static function collections(): iterable
    {
        yield 'single' => [[['home', '/']], '/', 'localhost', 'home', false];
        yield 'static' => [[['home', '/'], ['list', '/list']], '/list', 'localhost', 'list', false];
        yield 'dynamic' => [[['home', '/'], ['show', '/post/{id}']], '/post/42', 'localhost', 'show', false];
        yield 'ordered' => [[['show', '/post/{id}'], ['edit', '/post/edit']], '/post/edit', 'localhost', 'show', false];
        yield 'priority' => [[['show', '/post/{id}'], ['edit', '/post/edit', '', 1]], '/post/edit', 'localhost', 'edit', false];
        yield 'late host' => [[['home', '/'], ['profile', '/me', 'admin.test']], '/me', 'admin.test', 'profile', true];
        yield 'early host' => [[['admin', '/', 'admin.test'], ['fallback', '/']], '/', 'public.test', 'fallback', true];
        yield 'variable host' => [[['tenant', '/', '{name}.test'], ['fallback', '/']], '/', 'admin.test', 'tenant', true];
        yield 'wildcard first' => [[['any', '/'], ['tenant', '/', '{name}.test']], '/', 'blog.test', 'any', true];
        yield 'shared suffix' => [[['a', '/', 'a.example.test'], ['b', '/', 'b.example.test'], ['any', '/']], '/', 'b.example.test', 'b', true];
    }

    #[DataProvider('collections')]
    public function testCompiledSelection(array $entries, string $path, string $host, string $expected, bool $matchHost)
    {
        $routes = new RouteCollection();
        foreach ($entries as $entry) {
            $routes->add($entry[0], new Route($entry[1], host: $entry[2] ?? ''), $entry[3] ?? 0);
        }
        $dumper = new CompiledUrlMatcherDumper($routes);
        $context = new RequestContext(host: $host);
        $compiled = $dumper->getCompiledRoutes();
        self::assertSame($matchHost, $compiled[0]);
        self::assertSame($matchHost, $dumper->getCompiledRoutes(true)[0]);
        $result = (new CompiledUrlMatcher($compiled, $context))->match($path);
        self::assertSame($expected, $result['_route']);
        // The compiled matcher places _route before captures. UrlMatcher places it last.
        $attributes = (new UrlMatcher($routes, $context))->match($path);
        self::assertSame(['_route' => $expected] + $attributes, $result);
    }

    public function testChangesBetweenDumps()
    {
        $routes = new RouteCollection();
        $dumper = new CompiledUrlMatcherDumper($routes);
        self::assertFalse($dumper->getCompiledRoutes()[0]);
        $routes->add('home', new Route('/'));
        $routes->add('news', $news = new Route('/news'));
        $initial = $dumper->dump();
        self::assertFalse($dumper->getCompiledRoutes()[0]);
        $news->setHost('admin.test');
        self::assertTrue($dumper->getCompiledRoutes()[0]);
        self::assertNotSame($initial, $dumper->dump());
        $news->setHost('');
        self::assertSame($initial, $dumper->dump());
    }

    public function testOverriddenGetterIsCalledInOrder()
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('news', $news = new class('/news') extends Route {
            public int $calls = 0;

            public function getHost(): string
            {
                ++$this->calls;

                throw new LogicException('custom host');
            }
        });
        try {
            (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
            self::fail('Missing exception from host getter.');
        } catch (LogicException $e) {
            self::assertSame('custom host', $e->getMessage());
        }
        self::assertSame(1, $news->calls);
    }

    public function testDumperCallsRemainObservable()
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('news', new Route('/news'));
        $dumper = new class($routes) extends CompiledUrlMatcherDumper {
            public int $calls = 0;

            public function getRoutes(): RouteCollection
            {
                ++$this->calls;

                return parent::getRoutes();
            }
        };
        self::assertFalse($dumper->getCompiledRoutes()[0]);
        self::assertSame(2, $dumper->calls);
    }

    public function testLazyRouteIsInitializedOnlyByPhp()
    {
        $calls = 0;
        $lazy = (new ReflectionClass(Route::class))->newLazyGhost(static function (Route $route) use (&$calls) {
            ++$calls;
            $route->__construct('/news', host: 'admin.test');
        });
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('news', $lazy);
        self::assertSame(0, $calls);
        self::assertTrue((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes()[0]);
        self::assertSame(1, $calls);
    }
}
