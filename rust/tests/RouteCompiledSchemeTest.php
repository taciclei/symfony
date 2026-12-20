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
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteCompiledSchemeTest extends TestCase
{
    public static function restrictions(): iterable
    {
        foreach (['/entry', '/entry/{id}'] as $path) {
            yield $path.' plain' => [$path, 'http', 'read'];
            yield $path.' secure' => [$path, 'HTTPS', 'secure'];
            yield $path.' custom' => [$path, 'Custom', 'secure'];
            yield $path.' unknown' => [$path, 'other', null];
        }
    }

    #[DataProvider('restrictions')]
    public function testSchemeSelectionAndContextChanges(string $template, string $scheme, ?string $expected)
    {
        $routes = new RouteCollection();
        $path = str_replace('{id}', '42', $template);
        for ($i = 0; $i < 9; ++$i) {
            $routes->add('wrong'.$i, new Route($template, schemes: ['ftp', 'ws'], methods: 'DELETE'));
        }
        $routes->add('secure', new Route($template, schemes: ['https', 'custom'], methods: 'GET'));
        $routes->add('read', new Route($template, schemes: 'http', methods: 'GET'));
        $routes->add('write', new Route($template, schemes: 'https', methods: 'POST'));
        $context = new RequestContext('', 'HEAD', 'example.com', $scheme);
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        try {
            $result = $matcher->match($path);
            self::assertSame($expected, $result['_route']);
            self::assertSame($template === $path ? null : '42', $result['id'] ?? null);
        } catch (ResourceNotFoundException) {
            self::assertNull($expected);
        }
        $context->setScheme('https');
        $context->setMethod('PATCH');
        try {
            $matcher->match($path);
            self::fail('Expected restricted methods.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['GET', 'POST'], $e->getAllowedMethods());
        }
        $context->setMethod('POST');
        self::assertSame('write', $matcher->match($path)['_route']);
        $context->setMethod('GET');
        self::assertSame('read', $context->runWith(static fn () => $matcher->match($path)['_route'], scheme: 'http'));
        self::assertSame('secure', $matcher->match($path)['_route']);
    }

    public static function schemeKeys(): iterable
    {
        yield 'strict' => ['https', ['HTTPS' => 1], 'last'];
        yield 'null is absent' => ['http', ['http' => null], 'last'];
        yield 'false is present' => ['http', ['http' => false], 'first'];
        yield 'empty array' => ['custom', [], 'first'];
        yield 'zero' => ['custom', ['custom' => 0], 'first'];
        yield 'numeric index' => ['42', [42 => true], 'first'];
        yield 'binary' => ["X\0Y", ["x\0y" => 0], 'first'];
    }

    #[DataProvider('schemeKeys')]
    public function testSchemeKeys(string $scheme, array $schemes, string $expected)
    {
        $context = new RequestContext('', 'GET', 'localhost', $scheme);
        $rows = [
            [['_route' => 'first'], null, null, $schemes, false, false, null],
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

    public function testSchemeOverridesRunOnlyForEligibleCandidates()
    {
        $context = new class extends RequestContext {
            public int $calls = 0;

            public function getScheme(): string
            {
                return 1 === ++$this->calls ? 'http' : 'https';
            }
        };
        $routes = new RouteCollection();
        $routes->add('skip', new Route('/a', host: 'dev.example.com', schemes: 'https'));
        $routes->add('first', new Route('/a', schemes: 'https'));
        $routes->add('second', new Route('/a', schemes: 'https'));
        $routes->add('plain', new Route('/b'));
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        self::assertSame('plain', $matcher->match('/b')['_route']);
        self::assertSame(0, $context->calls);
        self::assertSame('second', $matcher->match('/a')['_route']);
        self::assertSame(2, $context->calls);
    }

    public function testConditionCanChangeTheSchemeBeforeDynamicSelection()
    {
        $context = new RequestContext();
        $condition = static function (int $id, RequestContext $context): bool {
            $context->setScheme('https');
            $context->setMethod('POST');

            return false;
        };
        $static = [
            [['_route' => 'other'], null, null, ['ws' => 1], false, false, null],
            [['_route' => 'check'], null, null, null, false, false, -1],
        ];
        $dynamic = [
            [['_route' => 'first'], ['id'], ['GET' => 1], ['https' => 1], false, false, null],
            [['_route' => 'last'], ['id'], null, null, false, false, null],
        ];
        $matcher = new CompiledUrlMatcher([false, ['/a/x' => $static], ['#^/a/([^/]+)(*MARK:1)$#D'], [1 => $dynamic], $condition], $context);
        self::assertSame(['_route' => 'first', 'id' => 'x'], $matcher->match('/a/x'));
        self::assertSame('POST', $context->getMethod());
        self::assertSame('https', $context->getScheme());
    }

    public function testFirstSchemeWinsAndTheContextIsRestored()
    {
        $routes = new RouteCollection();
        $routes->add('first', new Route('/a/{id}', schemes: ['https', 'custom'], methods: 'GET'));
        $routes->add('next', new Route('/a/{id}', schemes: 'ws', methods: 'GET'));
        $context = new RequestContext();
        $matcher = new class((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context) extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface {
            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                return ['target' => [$path, $route, $scheme]];
            }
        };
        $result = $matcher->match('/a/42');
        self::assertTrue($result['_scheme_redirect']);
        self::assertSame(['/a/42', 'first', 'https'], $result['target']);
        self::assertSame('42', $result['id']);
        self::assertSame('http', $context->getScheme());
    }

    public function testUninitializedSchemeIsReadOnlyWhenRequired()
    {
        $context = new RequestContext();
        (function () { unset($this->scheme); })->call($context);
        $routes = new RouteCollection();
        $routes->add('plain', new Route('/a'));
        $routes->add('secure', new Route('/b', schemes: 'https'));
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        self::assertSame('plain', $matcher->match('/a')['_route']);
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$scheme must not be accessed before initialization');
        $matcher->match('/b');
    }
}
