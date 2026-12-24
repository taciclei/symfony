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
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RoutePrefixTest extends TestCase
{
    public static function prefixes(): iterable
    {
        yield 'empty' => ['', '/target', true];
        yield 'only slashes' => ['///', '/target', true];
        yield 'root' => ['/', '/', true];
        yield 'multiple trailing slashes' => ['/target///', '/target', true];
        yield 'no segment boundary' => ['/tar', '/target', true];
        yield 'binary' => ["/a\0\xff", "/a\0\xffb", true];
        yield 'binary difference' => ["/a\0\xfe", "/a\0\xffb", false];
        yield 'case' => ['/Target', '/target', false];
        yield 'space before slash' => ['/target /', '/target', false];
        yield 'leading slash' => ['//target', '/target', false];
        yield 'longer prefix' => ['/targets', '/target', false];
        yield 'unicode' => ['/rés', '/résumé', true];
    }

    #[DataProvider('prefixes')]
    public function testCustomPrefixAndTrace(string $prefix, string $path, bool $matches)
    {
        $routes = new RouteCollection();
        $route = new class('/custom') extends Route {
            public CompiledRoute $result;

            public function compile(): CompiledRoute
            {
                return $this->result;
            }
        };
        $route->result = new CompiledRoute($prefix, '#^'.preg_quote($path, '#').'$#sD', [], []);
        $routes->add('custom', $route);
        $routes->add('fallback', new Route('/{rest}', ['rest' => '']));
        $matcher = new UrlMatcher($routes, new RequestContext());
        $debug = new TraceableUrlMatcher($routes, new RequestContext());
        $url = rawurlencode($path);

        foreach ([$matcher, $debug] as $engine) {
            for ($i = 0; $i < 2; ++$i) {
                self::assertSame($matches ? 'custom' : 'fallback', $engine->match($url)['_route']);
            }
        }
        $traces = $debug->getTraces($url);
        self::assertSame($matches ? TraceableUrlMatcher::ROUTE_MATCHES : TraceableUrlMatcher::ROUTE_DOES_NOT_MATCH, $traces[0]['level']);
        self::assertSame('custom', $traces[0]['name']);
    }

    public function testRejectedRouteStillReadsMethodsBeforeTheNextCandidate()
    {
        $log = new ArrayObject();
        $routes = new RouteCollection();
        $route = new class('/never') extends Route {
            public ArrayObject $log;

            public function compile(): CompiledRoute
            {
                $this->log[] = 'compile';

                return new class($this->log) extends CompiledRoute {
                    public function __construct(private ArrayObject $log)
                    {
                        parent::__construct('/never///', '#^/never$#sD', [], []);
                    }

                    public function getStaticPrefix(): string
                    {
                        $this->log[] = 'prefix';

                        return parent::getStaticPrefix();
                    }

                    public function getRegex(): string
                    {
                        throw new LogicException('A rejected prefix must skip the regex.');
                    }
                };
            }

            public function getMethods(): array
            {
                $this->log[] = 'methods';

                return ['POST'];
            }
        };
        $route->log = $log;
        $routes->add('rejected', $route);
        $routes->add('accepted', new Route('/next'));
        foreach ([UrlMatcher::class, TraceableUrlMatcher::class] as $class) {
            $matcher = new $class($routes, new RequestContext());
            for ($i = 0; $i < 2; ++$i) {
                $log->exchangeArray([]);
                self::assertSame('accepted', $matcher->match('/next')['_route']);
                self::assertSame(['compile', 'prefix', 'methods'], $log->getArrayCopy());
            }
        }
    }

    public function testPrefixChangesAfterMatchingAndDoesNotPolluteAllowedMethods()
    {
        $routes = new RouteCollection();
        $routes->add('moved', $route = new Route('/items', methods: ['POST']));
        $routes->add('final', new Route('/items', methods: ['PUT']));
        $matcher = new UrlMatcher($routes, new RequestContext());
        foreach ([['/items', ['POST', 'PUT']], ['/elsewhere', ['PUT']]] as [$pattern, $allowed]) {
            $route->setPath($pattern);
            try {
                $matcher->match('/items');
                self::fail('Expected a method mismatch.');
            } catch (MethodNotAllowedException $e) {
                self::assertSame($allowed, $e->getAllowedMethods());
            }
        }
        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/unknown');
    }
}
