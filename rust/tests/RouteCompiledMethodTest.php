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
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteCompiledMethodTest extends TestCase
{
    public static function restrictions(): iterable
    {
        foreach (['/entry', '/entry/{id}'] as $path) {
            yield $path.' GET' => [$path, 'GET', 'read'];
            yield $path.' HEAD' => [$path, 'HEAD', 'head'];
            yield $path.' POST' => [$path, 'POST', 'write'];
            yield $path.' custom' => [$path, 'PROPFIND', 'write'];
            yield $path.' denied' => [$path, 'PATCH', null];
        }
    }

    #[DataProvider('restrictions')]
    public function testOrderedSelectionAndMethodUnion(string $template, string $method, ?string $expected)
    {
        $routes = new RouteCollection();
        $path = str_replace('{id}', '007', $template);
        $routes->add('wrongHost', new Route($template, host: 'dev.example.com', methods: 'DELETE'));
        for ($i = 0; $i < 9; ++$i) {
            $routes->add('other'.$i, new Route($template, host: 'app.example.com', methods: ['PUT', 'OPTIONS']));
        }
        $routes->add('head', new Route($template, methods: 'HEAD'));
        $routes->add('read', new Route($template, methods: 'GET'));
        $routes->add('write', new Route($template, methods: ['POST', 'PUT', 'PROPFIND']));
        $routes->add('later', new Route($template, methods: ['GET', 'HEAD', 'POST']));
        $context = new RequestContext('', $method, 'app.example.com');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        try {
            $result = $matcher->match($path);
            self::assertSame($expected, $result['_route']);
            self::assertSame($path === $template ? null : '007', $result['id'] ?? null);
        } catch (MethodNotAllowedException $e) {
            self::assertNull($expected);
            self::assertSame(['PUT', 'OPTIONS', 'HEAD', 'GET', 'POST', 'PROPFIND'], $e->getAllowedMethods());
        }

        $context->setMethod('GET');
        self::assertSame('read', $matcher->match($path)['_route']);
        $context->setMethod('HEAD');
        self::assertSame('head', $matcher->match($path)['_route']);
    }

    public static function methodKeys(): iterable
    {
        yield 'HEAD accepts GET' => ['HEAD', ['GET' => 0], 'first'];
        yield 'HEAD accepts explicit HEAD' => ['HEAD', ['HEAD' => false], 'first'];
        yield 'GET ignores HEAD' => ['GET', ['HEAD' => true], 'last'];
        yield 'null is absent' => ['GET', ['GET' => null], 'last'];
        yield 'empty map' => ['PATCH', [], 'first'];
        yield 'numeric index' => ['42', [42 => true], 'first'];
        yield 'negative index' => ['-9', [-9 => 0], 'first'];
        yield 'leading zero' => ['01', [1 => true], 'last'];
        yield 'binary' => ["X\0Y", ["X\0Y" => 0], 'first'];
        yield 'truncated' => ["X\0Y", ['X' => true], 'last'];
    }

    #[DataProvider('methodKeys')]
    public function testCompiledMethodKeys(string $method, array $methods, string $expected)
    {
        $context = new RequestContext('', $method);
        $rows = [
            [['_route' => 'skip'], null, ['PUT' => true], null, false, false, null],
            [['_route' => 'first'], null, $methods, null, false, false, null],
            [['_route' => 'last'], null, null, null, false, false, null],
        ];
        $matcher = new CompiledUrlMatcher([false, ['/a' => $rows], [], [], null], $context);
        self::assertSame($expected, $matcher->match('/a')['_route']);
        foreach ($rows as $i => $row) {
            $rows[$i][1] = ['id'];
        }
        $matcher = new CompiledUrlMatcher([false, [], ['#^/a/([^/]+)(*MARK:1)$#D'], [1 => $rows], null], $context);
        self::assertSame(['_route' => $expected, 'id' => 'x'], $matcher->match('/a/x'));
    }

    public function testConditionAndSchemeAfterMethodRejection()
    {
        $checks = [];
        $condition = static function (int $id, RequestContext $context, $request, array $params) use (&$checks): bool {
            $checks[] = [$id, $context->getMethod(), $params];

            return false;
        };
        $rows = [
            [['_route' => 'wrong'], 'other.example.com', ['PATCH' => true], null, false, false, null],
            [['_route' => 'write'], null, ['PUT' => true], null, false, false, null],
            [['_route' => 'condition'], null, ['GET' => true], null, false, false, -1],
            [['_route' => 'secure'], null, ['DELETE' => true], ['https' => true], false, false, null],
            [['_route' => 'next'], null, ['POST' => true], null, false, false, null],
        ];
        $context = new RequestContext('', 'HEAD', 'app.example.com');
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], $condition], $context);
        try {
            $matcher->match('/a');
            self::fail('Expected both rejected methods.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['PUT', 'POST'], $e->getAllowedMethods());
        }
        self::assertSame([[-1, 'HEAD', ['_route' => 'condition']]], $checks);
        $context->setScheme('https');
        $context->setMethod('DELETE');
        self::assertSame('secure', $matcher->match('/a')['_route']);
        self::assertCount(2, $checks);
    }

    public function testStaticAndDynamicRejectionsAccumulateInOrder()
    {
        $routes = new RouteCollection();
        $routes->add('edit', new Route('/a/42', methods: ['POST', 'PUT']));
        $routes->add('view', new Route('/a/{id}', methods: ['GET', 'PUT']));
        $context = new RequestContext('', 'HEAD');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        self::assertSame(['_route' => 'view', 'id' => '42'], $matcher->match('/a/42'));
        $context->setMethod('PATCH');
        try {
            $matcher->match('/a/42');
            self::fail('Expected methods from both tables.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['POST', 'PUT', 'GET'], $e->getAllowedMethods());
        }
    }

    public function testRejectedCandidateLeavesReferencedCaptureUntouched()
    {
        $id = 'original';
        $allow = null;
        $rows = [
            [['_route' => 'first', 'id' => &$id], ['id'], ['GET' => &$allow], null, false, true, null],
            [['_route' => 'second'], ['id'], ['GET' => 0], null, false, true, null],
        ];
        $matcher = new CompiledUrlMatcher([false, [], ['#^/a/([^/]+)(*MARK:1)$#D'], [1 => $rows], null], new RequestContext('', 'HEAD'));
        self::assertSame(['_route' => 'second', 'id' => 'x'], $matcher->match('/a/x'));
        self::assertSame('original', $id);
        $allow = false;
        self::assertSame(['_route' => 'first', 'id' => 'y'], $matcher->match('/a/y'));
        self::assertSame('y', $id);
    }
}
