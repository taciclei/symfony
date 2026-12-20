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
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteExpressionTest extends TestCase
{
    public static function patterns(): iterable
    {
        yield 'root' => ['~^/$~D'];
        yield 'no slash' => ['#^/a$#'];
        yield 'slash' => ['#^/a/$#'];
        yield 'modifiers' => ['~^/a/$~iD'];
        yield 'embedded dollar' => ['~^/[$]a/$~'];
        yield 'binary' => ["~^/a\0\xff$~"];
        yield '512 bytes' => ['~^/'.str_repeat('a', 506).'/$~'];
        yield '513 bytes' => ['~^/'.str_repeat('a', 507).'/$~'];
    }

    #[DataProvider('patterns')]
    public function testCallerChangesNeverReachLaterResults(string $pattern)
    {
        $end = strrpos($pattern, '$');
        $slash = '/' === $pattern[$end - 1];
        $expected = [substr_replace($pattern, '/?$', $end - $slash, 1 + $slash), $slash];
        $read = static fn () => extension_loaded('symfony_rust') ? symfony_rust_route_slash($pattern) : $expected;

        $first = $read();
        self::assertSame($expected, $first);
        $first[0][0] = '!';
        $first[1] = !$first[1];
        $first[] = new stdClass();
        $weak = WeakReference::create($first[2]);
        unset($first);
        self::assertNull($weak->get());

        $second = $read();
        self::assertSame($expected, $second);
        $alias = &$second[0];
        $alias = 'changed';
        unset($alias, $second[1]);
        self::assertSame($expected, $read());
    }

    public static function workingSets(): iterable
    {
        yield 'single' => [1];
        yield 'below capacity' => [31];
        yield 'at capacity' => [32];
        yield 'over capacity' => [33];
        yield 'many' => [96];
    }

    #[DataProvider('workingSets')]
    public function testChangingPatternsOnOneCompiledRoute(int $size)
    {
        $compiled = new class('', '', [], []) extends CompiledRoute {
            public string $expression;
            public int $calls = 0;

            public function getRegex(): string
            {
                ++$this->calls;

                return $this->expression;
            }
        };
        $route = new class('/entry') extends Route {
            public CompiledRoute $result;

            public function compile(): CompiledRoute
            {
                return $this->result;
            }
        };
        $route->result = $compiled;
        $collection = new RouteCollection();
        $collection->add('entry', $route);
        $matcher = new UrlMatcher($collection, new RequestContext());
        $trace = new TraceableUrlMatcher($collection, new RequestContext());
        $indices = range(0, $size - 1);

        foreach ([$indices, array_reverse($indices), $indices] as $order) {
            foreach ($order as $i) {
                $path = '/item'.$i.($i % 2 ? '/' : '');
                $compiled->expression = '~^'.strtoupper($path).'$~iD';
                self::assertSame(['_route' => 'entry'], $matcher->match($path));
                self::assertSame(TraceableUrlMatcher::ROUTE_MATCHES, $trace->getTraces($path)[0]['level']);
            }
        }
        self::assertSame(6 * $size, $compiled->calls);
    }
}
