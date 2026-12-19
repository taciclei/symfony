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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;

final class RequestUriBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setFactory(null);
    }

    public function testCreationUsesNativePolicyAndPreservesFactoryArguments()
    {
        $arguments = $frames = [];
        $instance = new Request();
        Request::setFactory(static function (...$args) use (&$arguments, &$frames, $instance) {
            $arguments = $args;
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

            return $instance;
        });
        $body = fopen('php://memory', 'r+');
        try {
            $actual = Request::create('https://user:pass@example.test:8443/path?q=uri', 'post', ['q' => 'body'], ['cookie' => 'value'], ['upload' => null], ['SERVER_NAME' => 'ignored', 'HTTPS' => 'off'], $body);
            self::assertSame($instance, $actual);
            self::assertSame([['q' => 'uri'], ['q' => 'body'], [], ['cookie' => 'value'], ['upload' => null]], array_slice($arguments, 0, 5));
            self::assertSame($body, $arguments[6]);
            self::assertSame(['example.test', 'example.test:8443', 8443, 'on', 'user', 'pass', '/path?q=uri', 'q=uri', 'POST'], array_map(static fn ($key) => $arguments[5][$key], ['SERVER_NAME', 'HTTP_HOST', 'SERVER_PORT', 'HTTPS', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'REQUEST_URI', 'QUERY_STRING', 'REQUEST_METHOD']));
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_create', $frames, true));
        } finally {
            fclose($body);
        }
    }

    #[DataProvider('provideMethods')]
    public function testMethodControlsBodyAndContentType(string $method, bool $body, ?string $type)
    {
        $request = Request::create('/path?q=uri', $method, ['q' => 'parameter']);
        self::assertSame($body ? ['q' => 'parameter'] : [], $request->request->all());
        self::assertSame(['q' => $body ? 'uri' : 'parameter'], $request->query->all());
        self::assertSame($type, $request->server->get('CONTENT_TYPE'));
    }

    public static function provideMethods(): array
    {
        return [
            ['post', true, 'application/x-www-form-urlencoded'],
            ['PUT', true, 'application/x-www-form-urlencoded'],
            ['DELETE', true, 'application/x-www-form-urlencoded'],
            ['query', true, 'application/x-www-form-urlencoded'],
            ['PATCH', true, null],
            ['GET', false, null],
            ['custom', false, null],
        ];
    }

    public function testContentTypeUsesIssetAndKeepsEmptyStrings()
    {
        self::assertSame('', Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => ''])->server->get('CONTENT_TYPE'));
        self::assertSame('application/x-www-form-urlencoded', Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => null])->server->get('CONTENT_TYPE'));
        self::assertNull(Request::create('/', 'PATCH', [], [], [], ['CONTENT_TYPE' => null])->server->get('CONTENT_TYPE'));
    }

    public function testRawQueryAndBinaryPathSurviveWithoutRebuilding()
    {
        $uri = "/\xff?k.a=hello+world&amp;x=%FF&flag#fragment";
        $request = Request::create($uri);
        self::assertSame(['k_a' => 'hello world', 'x' => "\xff", 'flag' => ''], $request->query->all());
        self::assertSame("/\xff?k.a=hello+world&amp;x=%FF&flag", $request->server->get('REQUEST_URI'));
        self::assertSame('k.a=hello+world&amp;x=%FF&flag', $request->server->get('QUERY_STRING'));
    }

    public function testExplicitQueryParametersReplaceParsedValuesAndRebuildTheQuery()
    {
        $request = Request::create('/path?a[]=old&b=uri&0=zero', 'GET', ['a' => ['new'], 'c' => 'a b', 0 => 'replace']);
        self::assertSame(['a' => ['new'], 'b' => 'uri', 0 => 'replace', 'c' => 'a b'], $request->query->all());
        self::assertSame('/path?a%5B0%5D=new&b=uri&0=replace&c=a+b', $request->server->get('REQUEST_URI'));
    }

    public function testSchemeIsCaseSensitiveAndRelativeUrisKeepServerOverrides()
    {
        $request = Request::create('HTTPS://example.test', 'GET', [], [], [], ['HTTPS' => 'on', 'SERVER_PORT' => 9000]);
        self::assertFalse($request->server->has('HTTPS'));
        self::assertSame(80, $request->server->get('SERVER_PORT'));
        self::assertSame('/', $request->server->get('REQUEST_URI'));
        $request = Request::create('/relative', 'GET', [], [], [], ['HTTPS' => 'on', 'SERVER_PORT' => 9000]);
        self::assertSame('on', $request->server->get('HTTPS'));
        self::assertSame(9000, $request->server->get('SERVER_PORT'));
    }

    #[DataProvider('provideInvalidUris')]
    public function testInvalidUrisKeepErrorOrderingAndEarlierReferenceWrites(string $uri, string $message)
    {
        $path = $method = 'before';
        try {
            Request::create($uri, 'post', [], [], [], ['PATH_INFO' => &$path, 'REQUEST_METHOD' => &$method]);
            self::fail('Malformed URI must fail.');
        } catch (BadRequestException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame('', $path);
            self::assertSame('POST', $method);
            self::assertNull($error->getPrevious());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_create', array_column($error->getTrace(), 'function'), true));
        }
    }

    public static function provideInvalidUris(): array
    {
        return [
            ["0http://bad[host/\n", 'Invalid URI: Scheme is malformed.'],
            ['http://example.test:99999/', 'Invalid URI.'],
            ['http://us[er@bad[host/', 'Invalid URI: Userinfo is malformed.'],
            ["http://bad[host/\n", 'Invalid URI: Host is malformed.'],
            ["/back\\slash\n", 'Invalid URI: A URI cannot contain a backslash.'],
            ["/path?x=\t", 'Invalid URI: A URI cannot contain CR/LF/TAB characters.'],
            ["/path\0", 'Invalid URI: A URI must not start nor end with ASCII control characters or spaces.'],
            [':path', 'Invalid URI: Path is malformed.'],
        ];
    }

    public function testTypedServerReferencesKeepPartialWrites()
    {
        $holder = new class {
            public int $host = 7;
        };
        $name = $method = 'before';
        try {
            Request::create('https://example.test/path', 'post', [], [], [], ['SERVER_NAME' => &$name, 'HTTP_HOST' => &$holder->host, 'REQUEST_METHOD' => &$method]);
            self::fail('Typed server reference must reject the host.');
        } catch (TypeError $error) {
            self::assertSame('example.test', $name);
            self::assertSame('POST', $method);
            self::assertSame(7, $holder->host);
            self::assertStringContainsString('of type int', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    public function testServerAliasesObserveOrderedFinalWrites()
    {
        $shared = 'before';
        $request = Request::create('/path?q=value', 'GET', [], [], [], ['PATH_INFO' => &$shared, 'REQUEST_METHOD' => &$shared, 'REQUEST_URI' => &$shared, 'QUERY_STRING' => &$shared]);
        self::assertSame('q=value', $shared);
        foreach (['PATH_INFO', 'REQUEST_METHOD', 'REQUEST_URI', 'QUERY_STRING'] as $key) {
            self::assertSame('q=value', $request->server->get($key));
        }
    }

    public function testServerDestructorFailureStopsBeforeQueryStringAndFactory()
    {
        $error = new LogicException('Server value released.');
        $old = new class($error) {
            public function __construct(private Throwable $error)
            {
            }

            public function __destruct()
            {
                throw $this->error;
            }
        };
        $query = 'before';
        Request::setFactory(static fn () => self::fail('Factory must not run.'));
        try {
            Request::create('/path?q=value', 'GET', [], [], [], ['REQUEST_URI' => &$old, 'QUERY_STRING' => &$query]);
            self::fail('Destructor must fail.');
        } catch (LogicException $actual) {
            self::assertSame($error, $actual);
            self::assertSame('/path?q=value', $old);
            self::assertSame('before', $query);
            self::assertNull($actual->getPrevious());
        }
    }
}
