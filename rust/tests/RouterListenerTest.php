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
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\RequestContext;

final class RouterListenerTest extends TestCase
{
    #[DataProvider('provideParameters')]
    public function testAttributes(array $parameters, array $attributes, array $query = ['q' => '1'], array $initial = [])
    {
        $request = Request::create('http://localhost/path?q=1');
        $request->attributes->replace($initial);
        $before = $parameters;
        $this->listener($parameters)->onKernelRequest($this->event($request));

        self::assertSame($attributes, $request->attributes->all());
        self::assertSame($query, $request->query->all());
        self::assertSame($before, $parameters);

        // The parameters of the route must not follow the attributes.
        $request->attributes->set('id', 'changed');
        self::assertSame($attributes['_route_params'], $request->attributes->get('_route_params'));
    }

    public static function provideParameters(): iterable
    {
        yield 'plain' => [
            ['_route' => 'show', '_format' => 'json', '_controller' => 'C::show', 'id' => '42'],
            ['_route' => 'show', '_format' => 'json', '_controller' => 'C::show', 'id' => '42', '_route_params' => ['_format' => 'json', 'id' => '42']],
        ];
        yield 'none' => [[], ['_route_params' => []]];
        yield 'only internal' => [['_route' => null, '_controller' => ['C', 'm']], ['_route' => null, '_controller' => ['C', 'm'], '_route_params' => []]];
        yield 'integer names' => [['a', '12' => 'b', '_route' => 'r'], ['a', '12' => 'b', '_route' => 'r', '_route_params' => ['a', '12' => 'b']]];
        yield 'empty query' => [['_query' => [], 'id' => 1.5], ['_query' => [], 'id' => 1.5, '_route_params' => ['id' => 1.5]]];
        yield 'null query' => [['_query' => null], ['_query' => null, '_route_params' => []]];
        yield 'query of nulls' => [['_query' => ['z' => null]], ['_query' => ['z' => null], '_route_params' => []]];
        yield 'default query' => [['_query' => ['q' => 2, 'page' => 3]], ['_query' => ['q' => 2, 'page' => 3], '_route_params' => []], ['q' => '1', 'page' => '3']];
        yield 'attributes that remain in place' => [
            ['id' => '42', '_route' => 'show'],
            ['id' => '42', 'kept' => ['x'], '_route_params' => ['id' => '42'], '_route' => 'show'],
            ['q' => '1'],
            ['id' => 'old', 'kept' => ['x'], '_route_params' => 'old'],
        ];
        yield 'arrays that are replaced' => [
            ['id' => ['new']],
            ['id' => ['new'], '_route_params' => ['id' => ['new']]],
            ['q' => '1'],
            ['id' => ['old'], '_route_params' => ['old']],
        ];
        yield 'own route params' => [
            ['_route_params' => 'x', 'id' => '1'],
            ['_route_params' => ['_route_params' => 'x', 'id' => '1'], 'id' => '1'],
        ];
        yield 'mapping' => [
            ['_route' => 'show', 'id' => '1', 'name' => 'n', '_route_mapping' => ['id' => ['post', 'id'], 'name' => 'title']],
            ['_route' => 'show', 'post' => ['id' => '1'], 'title' => 'n', '_route_mapping' => ['id' => ['post', 'id'], 'name' => 'title'], '_route_params' => ['id' => '1', 'name' => 'n']],
        ];
        yield 'empty mapping' => [['_route_mapping' => [], 'id' => '1'], ['_route_mapping' => [], 'id' => '1', '_route_params' => ['_route_mapping' => [], 'id' => '1']]];
    }

    public function testAnInvalidQueryKeepsTheAttributes()
    {
        $request = Request::create('/');
        try {
            $this->listener(['_route' => 'bad', '_query' => 'x'])->onKernelRequest($this->event($request));
            self::fail('The query is invalid.');
        } catch (InvalidParameterException $e) {
            self::assertSame('Default "_query" must be an array of query parameters for route "bad".', $e->getMessage());
        }
        self::assertSame(['_route' => 'bad', '_query' => 'x'], $request->attributes->all());
    }

    public function testReferencesAndDestructors()
    {
        $id = '1';
        $request = Request::create('/');
        $seen = null;
        $request->attributes->set('old', new RouterListenerDestructor(static function () use ($request, &$seen) {
            $seen = array_keys($request->attributes->all());
        }));
        $this->listener(['id' => &$id, 'old' => null])->onKernelRequest($this->event($request));

        // The previous value goes away before the listener sets the parameters.
        self::assertSame(['old', 'id'], $seen);
        self::assertSame(['id' => '1', 'old' => null], $request->attributes->get('_route_params'));
    }

    #[IgnoreDeprecations]
    public function testOverriddenBags()
    {
        $request = Request::create('/');
        $request->attributes = new class extends ParameterBag {
            public array $calls = [];

            public function add(array $parameters = []): void
            {
                $this->calls[] = ['add', $parameters];
                parent::add($parameters);
            }

            public function set(string $key, mixed $value): void
            {
                $this->calls[] = ['set', $key, $value];
                parent::set($key, $value);
            }
        };
        $this->listener(['_route' => 'r', 'id' => '1'])->onKernelRequest($this->event($request));
        self::assertSame([['add', ['_route' => 'r', 'id' => '1']], ['set', '_route_params', ['id' => '1']]], $request->attributes->calls);
    }

    #[DataProvider('provideUris')]
    public function testLoggedUri(string $uri, array $server = [])
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $message, $context];
            }
        };
        $request = Request::create($uri, 'POST', [], [], [], $server);
        $this->listener(['_route' => 'r', 'id' => '1'], $logger)->onKernelRequest($this->event($request));

        self::assertSame([['info', 'Matched route "{route}".', [
            'route' => 'r',
            'route_parameters' => ['_route' => 'r', 'id' => '1'],
            'request_uri' => $request->getUri(),
            'method' => 'POST',
        ]]], $logger->records);
    }

    public static function provideUris(): iterable
    {
        yield ['http://localhost/'];
        yield ['https://localhost/a%20b'];
        yield ['http://Example.com:8080/a?b=2&a=1&c[]=x'];
        yield ['https://localhost:80/'];
        yield ['http://localhost:443/?a'];
        yield ['https://localhost:8443/?=x'];
        yield ['http://localhost/'.str_repeat('segment/', 60).'?q='.str_repeat('v', 300)];
        yield ['http://localhost/app.php/path?x=1', ['SCRIPT_FILENAME' => '/www/app.php', 'SCRIPT_NAME' => '/app.php']];
    }

    public function testAContextWithItsOwnAccessors()
    {
        $context = new class extends RequestContext {
            public array $calls = [];

            public function setBaseUrl(string $baseUrl): static
            {
                $this->calls[] = ['base', $baseUrl];

                return parent::setBaseUrl($baseUrl);
            }

            public function setMethod(string $method): static
            {
                $this->calls[] = ['method', $method];

                return parent::setMethod('x-'.$method);
            }

            public function setQueryString(?string $queryString): static
            {
                $this->calls[] = ['query', $queryString];

                return parent::setQueryString($queryString);
            }
        };
        $context->calls = [];
        $context->fromRequest(Request::create('http://localhost/a?b=1', 'put'));
        self::assertSame([['base', ''], ['method', 'PUT'], ['query', 'b=1']], $context->calls);
        self::assertSame('X-PUT', $context->getMethod());
    }

    public function testContextFromUnusualServerValues()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'get', 'SCRIPT_FILENAME' => '/www/app.php', 'SCRIPT_NAME' => '/sub/app.php', 'REQUEST_URI' => '/sub/app.php/a']);
        $context = new RequestContext();
        foreach ([[null, ''], [12, '12'], ['a=b', 'a=b']] as [$value, $expected]) {
            $request->server->set('QUERY_STRING', $value);
            $context->fromRequest($request);
            self::assertSame($expected, $context->getQueryString());
        }
        self::assertSame(['/sub/app.php', '/a', 'GET'], [$context->getBaseUrl(), $context->getPathInfo(), $context->getMethod()]);
    }

    private function listener(array $parameters, ?AbstractLogger $logger = null): RouterListener
    {
        $matcher = new class($parameters) implements RequestMatcherInterface {
            public function __construct(private array $parameters)
            {
            }

            public function matchRequest(Request $request): array
            {
                return $this->parameters;
            }
        };

        return new RouterListener($matcher, new RequestStack(), new RequestContext(), $logger);
    }

    private function event(Request $request): RequestEvent
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };

        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }
}

final class RouterListenerDestructor
{
    public function __construct(private Closure $callback)
    {
    }

    public function __destruct()
    {
        ($this->callback)();
    }
}
