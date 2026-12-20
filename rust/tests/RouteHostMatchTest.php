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
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteHostMatchTest extends TestCase
{
    public static function hosts(): iterable
    {
        foreach (['/entry', '/entry/{id}'] as $path) {
            yield $path.' plain' => [$path, '', 'any.example.com', []];
            yield $path.' literal' => [$path, 'SHOP.example.com', 'Shop.Example.COM', []];
            yield $path.' first label' => [$path, '{tenant}.example.com', 'Shop.example.com', ['tenant' => 'shop']];
            yield $path.' middle label' => [$path, 'shop.{tenant}.com', 'shop.Example.com', ['tenant' => 'example']];
            yield $path.' multiple labels' => [$path, '{site}.{tenant}.com', 'Shop.Example.com', ['site' => 'shop', 'tenant' => 'example']];
        }
    }

    #[DataProvider('hosts')]
    public function testSelectionInDeclarationOrder(string $path, string $pattern, string $host, array $captured)
    {
        $routes = new RouteCollection();
        $url = str_replace('{id}', '42', $path);
        for ($i = 0; $i < 9; ++$i) {
            $routes->add('wrong'.$i, new Route($path, host: 'v'.$i.'.example.com'));
        }
        $routes->add('first', new Route($path, ['meta' => ['a']], host: $pattern));
        $routes->add('next', new Route($path));
        $context = new RequestContext('', 'GET', $host);
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $trace = new TraceableUrlMatcher($routes, $context);
        foreach ([new UrlMatcher($routes, $context), $trace, new CompiledUrlMatcher($compiled, $context)] as $matcher) {
            $result = $matcher->match($url);
            self::assertSame('first', $result['_route']);
            foreach ($captured as $key => $value) {
                self::assertSame($value, $result[$key]);
            }
            if ($path !== $url) {
                self::assertSame('42', $result['id']);
            }
            $result['meta'][] = 'b';
            unset($result['_route']);
            self::assertSame(['a'], $matcher->match($url)['meta']);
        }

        $traces = $trace->getTraces($url);
        self::assertCount(10, $traces);
        self::assertSame('first', $traces[9]['name']);
    }

    public function testEarlierRestrictionsArePreserved()
    {
        $routes = new RouteCollection();
        $routes->add('skip', new Route('/a', host: 'skip.example.com', methods: 'DELETE'));
        $routes->add('write', new Route('/a', host: 'shop.example.com', methods: 'POST'));
        $routes->add('read', new Route('/a', host: 'shop.example.com', methods: 'GET'));
        $context = new RequestContext('', 'HEAD', 'shop.example.com');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        self::assertSame('read', $matcher->match('/a')['_route']);
        $context->setMethod('PATCH');
        try {
            $matcher->match('/a');
            self::fail('Expected a method mismatch.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['POST', 'GET'], $e->getAllowedMethods());
        }
        $context->setHost('other.example.com');
        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/a');
    }

    public function testDynamicRouteAfterLiteralHostMiss()
    {
        $routes = new RouteCollection();
        $routes->add('literal', new Route('/42', host: 'first.example.com'));
        $routes->add('fallback', new Route('/{id}', host: '{tenant}.example.com'));
        $context = new RequestContext('', 'GET', 'first.example.com');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        self::assertSame(['_route' => 'literal'], $matcher->match('/42'));
        $context->setHost('other.example.com');
        self::assertSame(['_route' => 'fallback', 'tenant' => 'other', 'id' => '42'], $matcher->match('/42'));
    }

    public function testEarlierConditionAndSchemeTakePrecedence()
    {
        $calls = [];
        $condition = static function (int $id, RequestContext $context, $request, array $attributes) use (&$calls): bool {
            $calls[] = [$id, $attributes['_route'], $context->getScheme()];

            return false;
        };
        $rows = [
            [['_route' => 'skip'], 'other.example.org', null, null, false, false, null],
            [['_route' => 'condition'], 'shop.example.org', null, null, false, false, -1],
            [['_route' => 'secure'], 'shop.example.org', null, ['https' => 0], false, false, null],
            [['_route' => 'plain'], null, null, null, false, false, null],
        ];
        $context = new RequestContext('', 'GET', 'shop.example.org');
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], $condition], $context);
        self::assertSame(['_route' => 'plain'], $matcher->match('/a'));
        $context->setScheme('https');
        self::assertSame(['_route' => 'secure'], $matcher->match('/a'));
        self::assertSame([[-1, 'condition', 'http'], [-1, 'condition', 'https']], $calls);
    }

    public static function variables(): iterable
    {
        yield 'named' => [['shop', 'id'], ['shop' => 'a', 'id' => 'b']];
        yield 'same name twice' => [['shop', 'shop'], ['shop' => 'b']];
        yield 'reserved name' => [['_route', 'id'], ['id' => 'b']];
        yield 'missing last' => [['shop', 'id', 'missing'], ['shop' => 'a', 'id' => 'b']];
        yield 'numeric name' => [['shop', '2'], ['shop' => 'a', 2 => 'b']];
        yield 'binary' => [["x\0\xff", 'id'], ["x\0\xff" => 'a', 'id' => 'b']];
        yield 'sparse' => [[1 => 'id'], ['id' => 'b']];
    }

    #[DataProvider('variables')]
    public function testNumberedCaptures(array $vars, array $expected)
    {
        $defaults = ['_route' => 'test', 'missing' => 'kept'];
        $rows = [[$defaults, $vars, null, null, false, true, null]];
        $matcher = new CompiledUrlMatcher([false, [], ['#^/([^/]+)/([^/]+)(*MARK:1)$#D'], [1 => $rows], null], new RequestContext());
        $first = $matcher->match('/a/b');
        self::assertSame($defaults + $expected, $first);
        $first['missing'] = 'changed';
        self::assertSame($defaults + $expected, $matcher->match('/a/b'));
    }

    public function testReferenceAtDestinationAfterAnOrdinaryWrite()
    {
        $id = 'before';
        $defaults = ['_route' => 'test', 'id' => &$id];
        $rows = [[$defaults, ['shop', 'id'], null, null, false, true, null]];
        $matcher = new CompiledUrlMatcher([false, [], ['#^/([^/]+)/([^/]+)(*MARK:1)$#D'], [1 => $rows], null], new RequestContext());
        $first = $matcher->match('/a/b');
        self::assertSame('b', $id);
        self::assertSame('a', $first['shop']);
        $second = $matcher->match('/c/d');
        self::assertSame('d', $id);
        self::assertSame('d', $first['id']);
        self::assertSame('c', $second['shop']);
    }

    public function testSlashesAndRootStillUseTheFirstEligibleRoute()
    {
        $routes = new RouteCollection();
        $routes->add('root', new Route('/', host: 'shop.example.org'));
        $routes->add('slash', new Route('/a/', host: 'shop.example.org'));
        $routes->add('bare', new Route('/a', host: 'shop.example.org'));
        $context = new RequestContext('', 'GET', 'SHOP.example.org');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        self::assertSame('root', $matcher->match('')['_route']);
        self::assertSame('slash', $matcher->match('/a/')['_route']);
        self::assertSame('bare', $matcher->match('/a')['_route']);
        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/a//');
    }
}
