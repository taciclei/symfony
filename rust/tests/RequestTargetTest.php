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

final class RequestTargetTest extends TestCase
{
    #[DataProvider('provideAuthorities')]
    public function testServerKeepsTheHostSpellingAndNormalizesExplicitPorts(string $uri, string $name, string $host, int $port, ?string $https, string $path)
    {
        $request = Request::create($uri, server: ['HTTPS' => 'existing', 'SERVER_PORT' => 123]);
        self::assertSame($name, $request->server->get('SERVER_NAME'));
        self::assertSame($host, $request->server->get('HTTP_HOST'));
        self::assertSame($port, $request->server->get('SERVER_PORT'));
        self::assertSame($https, $request->server->get('HTTPS'));
        self::assertSame($path, $request->server->get('REQUEST_URI'));
    }

    public static function provideAuthorities(): iterable
    {
        yield ['//Example.test/dir#next?ignored', 'Example.test', 'Example.test', 123, 'existing', '/dir'];
        yield ['//example.test/a:1/b#d?x=5', 'example.test', 'example.test:1', 1, 'existing', '/a:1/b'];
        yield ['//localhost:00080#end', 'localhost', 'localhost:80', 80, 'existing', '/'];
        yield ['https://host:443', 'host', 'host:443', 443, 'on', '/'];
        yield ['http://host:0?', 'host', 'host:0', 0, null, '/'];
        yield ['http://127.0.0.1:8080/p?q=1#end', '127.0.0.1', '127.0.0.1:8080', 8080, null, '/p?q=1'];
        yield ['https://[::1]:00443?ok#next', '[::1]', '[::1]:443', 443, 'on', '/?ok'];
        yield ['//[2001:DB8::a]:65535/p?q=3#r', '[2001:DB8::a]', '[2001:DB8::a]:65535', 65535, 'existing', '/p?q=3'];
        yield ['https://user:p:a@Host.test:8443/path?#after', 'Host.test', 'Host.test:8443', 8443, 'on', '/path'];
    }

    public function testQueryReplacementPreservesKeysAndCallerReferences()
    {
        $shared = 'a b';
        $parameters = [4 => &$shared, 'arr' => ['a&b' => 2], 'skip' => null, 'zero' => false];
        $request = Request::create('https://example.test:8443?4=x&amp;arr[0]=old&a=b#frag', 'gEt', $parameters);
        $encoded = '4=a+b&arr%5Ba%26b%5D=2&a=b&zero=0';
        self::assertSame('/?'.$encoded, $request->server->get('REQUEST_URI'));
        self::assertSame($encoded, $request->server->get('QUERY_STRING'));
        self::assertSame([4 => 'a b', 'arr' => ['a&b' => 2], 'a' => 'b', 'skip' => null, 'zero' => false], $request->query->all());
        self::assertSame([], $request->request->all());
        $shared = 'updated';
        self::assertSame('updated', $request->query->all()[4]);
        self::assertSame($encoded, $request->server->get('QUERY_STRING'));
    }

    public function testEmptyEncodedQueryDropsTheQuestionMark()
    {
        $request = Request::create('/p?a=old#b', 'HEAD', ['a' => null]);
        self::assertSame(['a' => null], $request->query->all());
        self::assertSame('/p', $request->server->get('REQUEST_URI'));
        self::assertSame('', $request->server->get('QUERY_STRING'));
    }

    public function testFragmentIsValidatedBeforeRemoval()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid URI: A URI cannot contain CR/LF/TAB characters.');
        Request::create("https://example.test:443/p#ignore\ttab", 'GET', ['q' => 'a']);
    }

    public function testPatchedParametersRemainInTheBody()
    {
        $request = Request::create('//host:9000/p?x=raw#tail', 'PATCH', ['x' => 'body']);
        self::assertSame(['x' => 'raw'], $request->query->all());
        self::assertSame(['x' => 'body'], $request->request->all());
        self::assertFalse($request->server->has('CONTENT_TYPE'));
        self::assertSame('/p?x=raw', $request->server->get('REQUEST_URI'));
    }
}
