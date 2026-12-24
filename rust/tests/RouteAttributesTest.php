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
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteAttributesTest extends TestCase
{
    public static function rows(): iterable
    {
        yield 'static' => ['/news', '/news', [], [], ['_route' => 'entry']];
        yield 'canonical' => ['/news/{id}', '/news/12', ['x' => 1, '_canonical_route' => 'show', 'id' => null], [], ['x' => 1, 'id' => '12', '_route' => 'show']];
        yield 'zero' => ['/{id}', '/0', ['_canonical_route' => '0'], [], ['id' => '0', '_route' => '0']];
        yield 'null' => ['/{id}', '/a', ['_canonical_route' => null], [], ['_canonical_route' => null, 'id' => 'a', '_route' => 'entry']];
        yield 'binary' => ['/{id}', '/%ff', ['_route' => 'old', 4 => false], [], ['_route' => 'entry', 4 => false, 'id' => "\xff"]];
        yield 'optional' => ['/{id}/{page}', '/x', ['page' => 3], [], ['page' => 3, 'id' => 'x', '_route' => 'entry']];
        yield 'property' => ['/{slug:post.name}', '/abc', [], [], ['_route_mapping' => ['slug' => ['post', 'name']], 'slug' => 'abc', '_route' => 'entry']];
        yield 'mapping' => ['/{id}', '/42', ['_route_mapping' => 'old'], ['mapping' => ['id' => 'article']], ['_route_mapping' => ['id' => 'article'], 'id' => '42', '_route' => 'entry']];
        yield 'empty mapping' => ['/{id}', '/42', [], ['mapping' => []], ['id' => '42', '_route' => 'entry']];
        yield 'custom mapping' => ['/{id}', '/42', [], ['mapping' => 'custom'], ['id' => '42', '_route' => 'entry', '_route_mapping' => 'custom']];
        yield 'reserved name' => ['/{_route}/{id}', '/foo/x', [], [], ['_route' => 'entry', 'id' => 'x']];
        yield 'reserved mapping' => ['/{_route_mapping}/{id}', '/foo/x', [], ['mapping' => ['id' => 'post']], ['_route_mapping' => ['id' => 'post'], 'id' => 'x', '_route' => 'entry']];
    }

    #[DataProvider('rows')]
    public function testCaptureOrderAndMetadata(string $pattern, string $path, array $defaults, array $options, array $expected)
    {
        $routes = new RouteCollection();
        $route = new Route($pattern, $defaults, [], $options);
        $routes->add('entry', $route);
        $before = $route->getDefaults();
        foreach ([UrlMatcher::class, TraceableUrlMatcher::class] as $class) {
            $matcher = new $class($routes, new RequestContext());
            for ($i = 0; $i < 3; ++$i) {
                $hit = $matcher->match($path);
                self::assertSame($expected, $hit);
                $hit['_route'] = 'edited';
                unset($hit['id']);
                self::assertSame($before, $route->getDefaults());
            }
        }
    }

    public function testReferencedDefaultsWriteInCaptureOrder()
    {
        $route = new Route('/{first}/{last}');
        $routes = new RouteCollection();
        $routes->add('entry', $route);
        $slot = 'initial';
        $defaults = ['first' => &$slot, 'last' => &$slot];
        (new ReflectionProperty(Route::class, 'defaults'))->setValue($route, $defaults);
        foreach ([new UrlMatcher($routes, new RequestContext()), new TraceableUrlMatcher($routes, new RequestContext())] as $matcher) {
            foreach (['b', 'c'] as $name) {
                $hit = $matcher->match('/a/'.$name);
                self::assertSame(['first' => $name, 'last' => $name, '_route' => 'entry'], $hit);
                self::assertSame($name, $slot);
                $hit['first'] = 'edited';
                self::assertSame('edited', $slot);
            }
        }
    }

    public function testProtectedMergersObserveTheOriginalCaptures()
    {
        $route = new Route('/{id}', ['_canonical_route' => 'article'], [], ['mapping' => ['id' => 'item']]);
        $routes = new RouteCollection();
        $routes->add('entry', $route);
        $context = new RequestContext();
        $ordinary = new UrlMatcher($routes, $context);
        $ordinary->match('/0');
        $matcher = new class($routes, $context) extends UrlMatcher {
            public array $seen = [];

            protected function mergeDefaults(array $params, array $defaults): array
            {
                $this->seen[] = [$params, $defaults];

                return ['virtual' => true] + parent::mergeDefaults($params, $defaults);
            }
        };
        foreach (['a', 'b'] as $value) {
            self::assertTrue($matcher->match('/'.$value)['virtual']);
            self::assertSame([[0 => '/'.$value, 'id' => $value, 1 => $value, '_route' => 'article', '_route_mapping' => ['id' => 'item']], []], $matcher->seen[array_key_last($matcher->seen)]);
        }
    }

    public function testRouteGettersRemainVirtual()
    {
        $route = new class('/{id}') extends Route {
            public int $calls = 0;

            public function getDefaults(): array
            {
                return ['from' => ++$this->calls] + parent::getDefaults();
            }

            public function getOption(string $name): mixed
            {
                return 'mapping' === $name ? ['id' => $this->calls] : parent::getOption($name);
            }
        };
        $routes = new RouteCollection();
        $routes->add('entry', $route);
        foreach ([UrlMatcher::class, TraceableUrlMatcher::class] as $class) {
            $matcher = new $class($routes, new RequestContext());
            $matcher->match('/a');
            $before = $route->calls;
            $hit = $matcher->match('/b');
            self::assertSame($before + 1, $hit['from']);
            self::assertSame(['id' => $before + 1], $hit['_route_mapping']);
        }
    }
}
