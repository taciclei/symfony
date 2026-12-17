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
use Symfony\Component\HttpFoundation\Request;

final class RequestPreparationTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setFactory(null);
    }

    #[DataProvider('provideTargets')]
    public function testServerKeepsTheOriginalPathAndOnlyDecodesQueryParameters(string $uri, string $target, string $query, array $parameters)
    {
        $request = Request::create($uri);
        self::assertSame($target, $request->server->get('REQUEST_URI'));
        self::assertSame($query, $request->server->get('QUERY_STRING'));
        self::assertSame($parameters, $request->query->all());
    }

    public static function provideTargets(): iterable
    {
        yield ['/', '/', '', []];
        yield ['/?', '/', '', []];
        yield ['/path?', '/path', '', []];
        yield ['http://example.test', '/', '', []];
        yield ['https://example.test?', '/', '', []];
        yield ['https://example.test?x=1', '/?x=1', 'x=1', ['x' => '1']];
        yield ['https://example.test//sub?x=1&amp;y=x+y', '//sub?x=1&amp;y=x+y', 'x=1&amp;y=x+y', ['x' => '1', 'y' => 'x y']];
        yield ['/a?x=a?b&arr[]=1', '/a?x=a?b&arr[]=1', 'x=a?b&arr[]=1', ['x' => 'a?b', 'arr' => ['1']]];
        yield ["/raw\xff?x=%ff", "/raw\xff?x=%ff", 'x=%ff', ['x' => "\xff"]];
        yield ['/path?x=y#ignored', '/path?x=y', 'x=y', ['x' => 'y']];
    }

    public function testBodyAndCredentialsKeepServerOrderAndCallerReferences()
    {
        $shared = 'body';
        $body = ['field' => &$shared];
        $original = ['HTTP_HOST' => 'before', 'SERVER_PORT' => 9090, 'CONTENT_TYPE' => null, 'HTTPS' => 'off'];
        $request = Request::create('https://user:p:a@Host.test/search?raw=yes', 'qUeRy', $body, ['c' => 'ok'], [], $original, 'payload');
        $shared = 'later';
        self::assertSame('before', $original['HTTP_HOST']);
        self::assertNull($original['CONTENT_TYPE']);
        self::assertSame('later', $request->request->get('field'));
        self::assertSame(['raw' => 'yes'], $request->query->all());
        self::assertSame(['c' => 'ok'], $request->cookies->all());
        self::assertSame('payload', $request->getContent());
        self::assertSame('QUERY', $request->getMethod());
        self::assertSame('Host.test', $request->headers->get('host'));
        self::assertSame('application/x-www-form-urlencoded', $request->headers->get('Content-Type'));
        self::assertSame('Basic '.base64_encode('user:p:a'), $request->headers->get('Authorization'));
        self::assertSame(443, $request->server->get('SERVER_PORT'));
        self::assertSame(['PATH_INFO', 'REQUEST_METHOD', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'REQUEST_URI', 'QUERY_STRING'], array_slice($request->server->keys(), -6));
    }

    public function testFactoryReceivesDecodedQueryAndCanReplaceTheRequest()
    {
        $replacement = new Request();
        $seen = [];
        Request::setFactory(static function (...$arguments) use ($replacement, &$seen) {
            $seen = $arguments;

            return $replacement;
        });
        self::assertSame($replacement, Request::create('https://example.test?q=a+b', 'post', ['a' => 'b']));
        self::assertSame(['q' => 'a b'], $seen[0]);
        self::assertSame(['a' => 'b'], $seen[1]);
        self::assertSame('/?q=a+b', $seen[5]['REQUEST_URI']);
    }

    public function testConstructorFailurePreservesEarlierBagsAndStopsBeforeServerAssignment()
    {
        new Request();
        $request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        try {
            $request->initialize(['q' => 1], ['body' => 2], ['attr' => 3], ['c' => 4], ['bad' => false], ['HTTP_HOST' => 'late']);
            self::fail('Expected file validation to fail.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('An uploaded file must be an array or an instance of UploadedFile.', $exception->getMessage());
        }
        self::assertSame(['body' => 2], $request->request->all());
        self::assertSame(['q' => 1], $request->query->all());
        self::assertSame(['attr' => 3], $request->attributes->all());
        self::assertSame(['c' => 4], $request->cookies->all());
        self::assertFalse(isset($request->files));
        self::assertFalse(isset($request->server));
        self::assertFalse(isset($request->headers));
        $request->initialize(['again' => 'yes'], server: ['HTTP_HOST' => 'after']);
        self::assertSame('yes', $request->query->get('again'));
        self::assertSame('after', $request->headers->get('host'));
    }

    public function testReentrantHeaderConversionSeesNewBagsAndNoHeaderYet()
    {
        new Request();
        $request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        $value = new class($request) implements Stringable {
            public array $seen = [];

            public function __construct(private Request $outer)
            {
            }

            public function __toString(): string
            {
                $inner = Request::create('/inner?name=inner');
                $this->seen[] = [$this->outer->query->get('name'), $inner->query->get('name'), isset($this->outer->server), isset($this->outer->headers)];

                return 'converted';
            }
        };
        $request->initialize(['name' => 'outer'], server: ['HTTP_X_SAMPLE' => $value]);
        self::assertSame([['outer', 'inner', true, false]], $value->seen);
        self::assertSame('converted', $request->headers->get('X-Sample'));
        self::assertSame($value, $request->server->get('HTTP_X_SAMPLE'));
    }

    public function testSeparateRequestsKeepDistinctBagsAndReferencesRemainCollectible()
    {
        $input = [];
        $request = Request::create('/a', 'POST', ['cycle' => &$input]);
        $next = Request::create('/b');
        $input = $request;
        $reference = WeakReference::create($request);
        foreach (['request', 'query', 'attributes', 'cookies', 'files', 'server', 'headers'] as $name) {
            self::assertNotSame($request->$name, $next->$name);
        }
        self::assertSame($request, $request->request->all()['cycle']);
        unset($input, $request);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }
}
