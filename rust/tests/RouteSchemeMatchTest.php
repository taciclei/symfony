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
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteSchemeMatchTest extends TestCase
{
    public static function queries(): iterable
    {
        yield 'unrestricted' => [[], 'https', false];
        yield 'first' => [['HTTPS'], 'https', true];
        yield 'case' => [['http'], 'HtTp', true];
        yield 'late' => [['file', 'HTTP', 'https'], 'hTtPS', true];
        yield 'missing' => [['http'], 'https', false];
        yield 'custom' => [['web+app'], 'Web+App', true];
        yield 'numeric' => [['0'], '00', false];
        yield 'numeric exact' => [['0'], '0', true];
        yield 'high bytes' => [["a\xff\0"], "A\xff\0", true];
        yield 'different high bytes' => [["a\xfe\0"], "A\xff\0", false];
        yield 'extended Latin' => [['É'], 'é', false];
        yield 'named keys' => [['primary' => 'https'], 'HTTPS', true];
        yield 'sparse' => [[1 => 'ftp', 4 => 'wss'], 'WSS', true];
        foreach ([16, 17, 255, 256, 257, 512, 2049] as $size) {
            yield 'length '.$size => [[str_repeat('w', $size)], str_repeat('W', $size), true];
            yield 'last byte '.$size => [[str_repeat('w', $size - 1).'x'], str_repeat('W', $size), false];
        }
    }

    #[DataProvider('queries')]
    public function testSchemeQuery(array $schemes, string $query, bool $expected)
    {
        $route = new Route('/a', schemes: $schemes);
        $stored = $route->getSchemes();
        self::assertSame($expected, $route->hasScheme($query));
        self::assertSame($expected, $route->hasScheme($query));
        self::assertSame($stored, $route->getSchemes());
        $native = extension_loaded('symfony_rust') ? symfony_rust_route_scheme($query, $route) : (array_is_list($stored) ? in_array(strtolower($query), $stored, true) : null);
        self::assertSame(array_is_list($stored) ? $expected : null, $native);

        $route->setSchemes([]);
        self::assertFalse($route->hasScheme($query));
        $route->setSchemes($schemes);
        self::assertSame($expected, $route->hasScheme($query));
    }

    public function testOnlyTheQueryIsLowercasedAfterRestoringData()
    {
        $route = new Route('/a');
        $state = $route->__serialize();
        $value = 'HTTPS';
        $state['schemes'] = [true, 0, null, new stdClass(), &$value];
        $route->__unserialize($state);

        self::assertFalse($route->hasScheme('HTTPS'));
        self::assertFalse($route->hasScheme('0'));
        $value = 'https';
        self::assertTrue($route->hasScheme('HTTPS'));
        $value = 'http';
        self::assertFalse($route->hasScheme('HTTPS'));
        self::assertTrue($route->hasScheme('http'));
    }

    public function testSelectionWithChangingContext()
    {
        foreach (['/entry', '/entry/{id}'] as $path) {
            $url = str_replace('{id}', '42', $path);
            $routes = new RouteCollection();
            $routes->add('secure', new Route($path, schemes: ['HTTPS', 'WSS']));
            $routes->add('plain', new Route($path, schemes: 'http'));
            $routes->add('any', new Route($path));
            $context = new RequestContext();
            $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
            $trace = new TraceableUrlMatcher($routes, $context);
            $matchers = [new UrlMatcher($routes, $context), $trace, new CompiledUrlMatcher($compiled, $context)];

            foreach (['http' => 'plain', 'https' => 'secure', 'ftp' => 'any', 'wss' => 'secure'] as $scheme => $expected) {
                $context->setScheme($scheme);
                foreach ($matchers as $matcher) {
                    self::assertSame($expected, $matcher->match($url)['_route']);
                }
                $traces = $trace->getTraces($url);
                self::assertSame($expected, end($traces)['name']);
                if ('secure' !== $expected) {
                    self::assertSame(TraceableUrlMatcher::ROUTE_ALMOST_MATCHES, $traces[0]['level']);
                    self::assertSame(sprintf('Scheme "%s" does not match any of the required schemes (https, wss)', $scheme), $traces[0]['log']);
                }
            }
        }
    }

    public function testLazyRouteIsInitializedOnlyByThePublicRead()
    {
        $calls = 0;
        $route = (new ReflectionClass(Route::class))->newLazyGhost(static function (Route $route) use (&$calls): void {
            ++$calls;
            $route->__construct('/a', schemes: ['HTTPS']);
        });
        self::assertNull(extension_loaded('symfony_rust') ? symfony_rust_route_scheme('https', $route) : null);
        self::assertSame(0, $calls);
        self::assertTrue($route->hasScheme('hTTps'));
        self::assertFalse($route->hasScheme('http'));
        self::assertSame(1, $calls);
    }

    public function testRouteOverrideRemainsObservable()
    {
        $route = new class('/a', schemes: ['https']) extends Route {
            public array $queries = [];

            public function hasScheme(string $scheme): bool
            {
                $this->queries[] = $scheme;

                return !parent::hasScheme($scheme);
            }
        };
        $routes = new RouteCollection();
        $routes->add('custom', $route);
        $routes->add('next', new Route('/a'));
        $context = new RequestContext();
        foreach ([new UrlMatcher($routes, $context), new TraceableUrlMatcher($routes, $context)] as $matcher) {
            $context->setScheme('http');
            self::assertSame('custom', $matcher->match('/a')['_route']);
            $context->setScheme('https');
            self::assertSame('next', $matcher->match('/a')['_route']);
        }
        self::assertSame(['http', 'https', 'http', 'https'], $route->queries);
    }
}
