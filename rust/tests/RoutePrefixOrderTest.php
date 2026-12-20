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
use Symfony\Component\Routing\Matcher\Dumper\StaticPrefixCollection;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RoutePrefixOrderTest extends TestCase
{
    public static function siblings(): iterable
    {
        yield 'first' => ['/A/news', '/A/edit', '/A/'];
        yield 'same' => ['/A/news', '/A/news', '/A/news'];
        yield 'escaped' => ['/A\.html', '/A\+json', '/A'];
        yield 'multibyte' => ['/café', '/cafè', '/caf'];
        yield 'bytes' => ["/a\0b", "/a\0c", "/a\0"];
        yield 'fixed group' => ['/A(ab)/edit', '/A(ab)/view', '/A(ab)/'];
        yield 'variable group' => ['/A(a+)/edit', '/A(a+)/view', '/A'];
        yield 'possessive' => ['/A([^/]++)/edit', '/A([^/]++)/view', '/A([^/]++)/'];
        yield 'end of path' => ['/A', '/A/path', '/A'];
    }

    #[DataProvider('siblings')]
    public function testEarlierSiblingAndStableOrder(string $first, string $next, string $common)
    {
        foreach (['', '/api/v1', '/fr/été'] as $base) {
            $tree = new StaticPrefixCollection($base.'/');
            $entries = [];
            foreach ([$first, '/B', '/C', '/D', '/E', '/F', $next] as $i => $path) {
                $entries['r'.$i] = new Route('/route'.$i);
                $tree->addRoute($base.$path, ['r'.$i, $entries['r'.$i]]);
            }
            $items = $tree->getRoutes();
            self::assertCount(6, $items);
            self::assertInstanceOf(StaticPrefixCollection::class, $items[0]);
            self::assertSame($base.$common, $items[0]->getPrefix());
            self::assertSame(['r0', 'r6', 'r1', 'r2', 'r3', 'r4', 'r5'], array_keys($tree->populateCollection(new RouteCollection())->all()));
            self::assertSame($entries['r6'], $items[0]->getRoutes()[1][1]);
        }
    }

    public function testWildcardStopsReorderingOnBothSides()
    {
        foreach ([
            ['/A/a', '/(.*)', '/B', '/C', '/D', '/E', '/A/b'],
            ['/(.*)/a', '/B', '/C', '/D', '/E', '/(.*)/b'],
            ['/A/a', '/B', '/C', '/D', '/E', '/(.*)', '/A/b'],
        ] as $paths) {
            $tree = new StaticPrefixCollection();
            $entries = [];
            foreach ($paths as $i => $path) {
                $entries['r'.$i] = new Route('/route'.$i);
                $tree->addRoute($path, ['r'.$i, $entries['r'.$i]]);
            }
            self::assertCount(count($paths), $tree->getRoutes());
            self::assertSame($entries, $tree->populateCollection(new RouteCollection())->all());
        }
    }

    public function testLiteralParentDoesNotBlockNestedChildren()
    {
        $tree = new StaticPrefixCollection();
        foreach (['/A/a', '/B', '/C', '/D', '/', '/A/b', '/A/c'] as $i => $path) {
            $tree->addRoute($path, ['r'.$i, new Route('/route'.$i)]);
        }
        self::assertCount(5, $tree->getRoutes());
        self::assertSame('/A/', $tree->getRoutes()[0]->getPrefix());
        self::assertSame(['r0', 'r5', 'r6', 'r1', 'r2', 'r3', 'r4'], array_keys($tree->populateCollection(new RouteCollection())->all()));
    }

    public function testCompiledMatcherRespectsWildcardAndMethodOrder()
    {
        $routes = new RouteCollection();
        $routes->add('edit', new Route('/A/{id}/edit', [], [], [], '', [], ['POST']));
        $routes->add('fallback', new Route('/{section}/{id}/view', [], [], [], '', [], ['GET']));
        foreach (range('B', 'K') as $section) {
            $routes->add($section, new Route('/'.$section.'/{slug}'));
        }
        $routes->add('view', new Route('/A/{id}/view', [], [], [], '', [], ['GET', 'POST']));
        $dumper = new CompiledUrlMatcherDumper($routes);
        self::assertSame($dumper->dump(), (new CompiledUrlMatcherDumper($routes))->dump());
        $context = new RequestContext();
        foreach ([new UrlMatcher($routes, $context), new CompiledUrlMatcher($dumper->getCompiledRoutes(), $context)] as $matcher) {
            $context->setMethod('GET');
            self::assertSame('fallback', $matcher->match('/A/42/view')['_route']);
            self::assertSame('K', $matcher->match('/K/news')['_route']);
            try {
                $matcher->match('/A/42/edit');
                self::fail('Editing requires POST.');
            } catch (MethodNotAllowedException $e) {
                self::assertSame(['POST'], $e->getAllowedMethods());
            }
            $context->setMethod('POST');
            self::assertSame('edit', $matcher->match('/A/42/edit')['_route']);
            self::assertSame('view', $matcher->match('/A/42/view')['_route']);
        }
    }
}
