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
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouteCompiler;

final class RouteCompiledPatternTest extends TestCase
{
    public static function paths(): iterable
    {
        yield 'text' => ['/news.html', [], [], '{^/news\.html$}sD'];
        yield 'symbols' => ['/a+#b&c', [], [], '{^/a\+\#b&c$}sD'];
        yield 'raw bytes' => ["/a\0\xff", [], [], "{^/a\\000\xff$}sD"];
        yield 'required' => ['/{id}', [], ['id' => '\d+'], '{^/(?P<id>\d+)$}sD'];
        yield 'optional' => ['/{id}', ['id' => null], [], '{^/(?P<id>[^/]++)?$}sD'];
        yield 'important' => ['/{!id}', ['id' => null], [], '{^/(?P<id>[^/]++)$}sD'];
        yield 'nested' => ['/news/{year}/{month}', ['year' => '2026', 'month' => '01'], [], '{^/news(?:/(?P<year>[^/]++)(?:/(?P<month>[^/]++))?)?$}sD'];
        yield 'leading optional' => ['/{year}/{month}', ['year' => '2026', 'month' => '01'], [], '{^/(?P<year>[^/]++)?(?:/(?P<month>[^/]++))?$}sD'];
        yield 'extension' => ['/{page}.{format}', ['format' => 'html'], [], '{^/(?P<page>[^/\.]++)(?:\.(?P<format>[^/]++))?$}sD'];
        yield 'alternate' => ['/{lang}/{id}', [], ['lang' => '(en|fr)', 'id' => '\d{1,8}'], '{^/(?P<lang>(?:en|fr))/(?P<id>\d{1,8})$}sD'];
    }

    #[DataProvider('paths')]
    public function testPathExpression(string $path, array $defaults, array $requirements, string $expected)
    {
        $route = new Route($path, $defaults, $requirements);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($expected, RouteCompiler::compile($route)->getRegex());
        }
    }

    public function testHostAndUtf8Modifiers()
    {
        $route = new Route('/café/{slug}', [], ['slug' => '\p{L}+', 'tenant' => '[a-z]+'], ['utf8' => true], '{tenant}.example.org');
        for ($i = 0; $i < 3; ++$i) {
            $compiled = RouteCompiler::compile($route);
            self::assertSame('{^/café/(?P<slug>\p{L}+)$}sDu', $compiled->getRegex());
            self::assertSame('{^(?P<tenant>[a-z]+)\.example\.org$}sDiu', $compiled->getHostRegex());
            self::assertSame(['tenant', 'slug'], $compiled->getVariables());
        }
    }

    public function testNestedOptionalRoundTrip()
    {
        $routes = new RouteCollection();
        $routes->add('archive', new Route('/archive/{year}/{month}', ['year' => '2026', 'month' => '01'], ['year' => '\d{4}', 'month' => '\d{2}']));
        $context = new RequestContext();
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $generator = new UrlGenerator($routes, $context);
        foreach ([new UrlMatcher($routes, $context), new CompiledUrlMatcher($compiled, $context)] as $matcher) {
            foreach (['/archive' => ['2026', '01'], '/archive/2024' => ['2024', '01'], '/archive/2025/12' => ['2025', '12']] as $url => [$year, $month]) {
                $values = $matcher->match($url);
                self::assertSame($year, $values['year']);
                self::assertSame($month, $values['month']);
                self::assertSame($url, $generator->generate('archive', ['year' => $year, 'month' => $month]));
            }
        }
    }
}
