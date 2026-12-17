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
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RequestContextAwareInterface;

final class UrlHelperBoundaryTest extends TestCase
{
    public static function provideRequestUrls(): iterable
    {
        yield 'root ignores base' => ['/asset', '/a', '/a', 'host/asset'];
        yield 'replace last segment' => ['img', '/a/b/c', '', 'uri:/a/b/img'];
        yield 'directory keeps slashes' => ['img', '/a/b//', '', 'uri:/a/b//img'];
        yield 'no separator' => ['img', 'index', '', 'uri:/img'];
        yield 'empty prefix' => ['img', '', '', 'uri:/img'];
        yield 'zero string' => ['0', '/a/b', '', 'uri:/a/0'];
        yield 'untouched traversal' => ['../img', '/b/c', '', 'uri:/b/../img'];
        yield 'binary' => ["a\0\xff", "/\xfe/b", '', "uri:/\xfe/a\0\xff"];
        yield 'index without slash' => ['', '/', '/base', 'host/base'];
        yield 'index with slash' => ['', '/', '/base/', 'host/base/'];
        yield 'empty query' => ['#id', '/a', '/base/a?', 'host/base/a?#id'];
        yield 'zero query' => ['#id', '/a', '/base/a?0', 'host/base/a?0#id'];
        yield 'query includes question marks' => ['', '/a', '/base/a?a?b=c', 'host/base/a?a?b=c'];
        yield 'replace query' => ['?y=2', '/a', '/base/a?x=1', 'host/base/a?y=2'];
        yield 'bare question mark' => ['?', '/a', '/base/a?x', 'host/base/a?'];
        yield 'drop first byte' => ['#id', 'path', '/base/other', 'host/baseath#id'];
        yield 'raw query bytes' => ['#id', '/x', "/x?\xff", "host/base/x?\xff#id"];
        yield 'contains transport' => ['?url=a://b', '/x', '', '?url=a://b'];
        yield 'authority' => ['//other', '/x', '', '//other'];
        yield 'scheme' => ['A+1.b-c:abc', '/x', '', 'A+1.b-c:abc'];
        yield 'digit prefix' => ['1ab:cd', '/x', '', 'uri:/1ab:cd'];
        yield 'leading space' => [' mailto:user', '/x', '', 'uri:/ mailto:user'];
    }

    #[DataProvider('provideRequestUrls')]
    public function testRequestUrls(string $path, string $info, string $uri, string $expected)
    {
        $stack = new RequestStack();
        $stack->push(new UrlBoundaryRequest($info, $uri));
        $stack->push(Request::create('https://sub.test/sub'));
        $helper = new UrlHelper($stack, new RequestContext(host: 'ignored.test'));

        self::assertSame($expected, $helper->getAbsoluteUrl($path));
    }

    public static function provideContextUrls(): iterable
    {
        yield 'no host' => ['x', '', 'http', 42, '/here', 'q=1', 'x'];
        yield 'standard HTTP' => ['x', 'site', 'http', 80, '/here', '', 'http://site/base/x'];
        yield 'standard HTTPS' => ['x', 'site', 'https', 443, '/here', '', 'https://site/base/x'];
        yield 'nonstandard HTTP' => ['x', 'site', 'http', 443, '/', '', 'http://site:443/base/x'];
        yield 'zero port' => ['x', 'site', 'https', 0, '/', '', 'https://site:0/base/x'];
        yield 'unknown scheme' => ['/r', 'site', 'file', 20, '/', '', 'file://site/r'];
        yield 'zero host' => ['x', '0', 'http', 80, '/', '', 'http://0/base/x'];
        yield 'ignore zero query' => ['#id', 's', 'http', 80, '/p', '0', 'http://s/base/p#id'];
        yield 'preserve query' => ['', 's', 'http', 80, '/x', 'a=1', 'http://s/base/x?a=1'];
        yield 'replace query' => ['?r', 's', 'http', 80, 'x', 'old', 'http://s/base/x?r'];
        yield 'context with bare query' => ['?', 's', 'http', 80, '/x', 'old', 'http://s/base/x?'];
        yield 'root with port' => ['/x', '[::1]', 'https', 444, '/p', 'old', 'https://[::1]:444/x'];
        yield 'opaque path' => ["\0\xff/y", 's', 'http', 80, '/x', '', "http://s/base/\0\xff/y"];
        yield 'opaque query' => ['#x', 's', 'http', 80, '/p', "a\0\xff", "http://s/base/p?a\0\xff#x"];
    }

    #[DataProvider('provideContextUrls')]
    public function testContextUrls(string $path, string $host, string $scheme, int $port, string $info, string $query, string $expected)
    {
        $context = new RequestContext('/base/', 'GET', $host, $scheme, $port, $port, $info, $query);
        $helper = new UrlHelper(new RequestStack(), $context);

        self::assertSame($expected, $helper->getAbsoluteUrl($path));
        self::assertSame($path, $helper->getRelativePath($path));
    }

    public function testVirtualRelativeMethodOnlyBypassesNetworkReferences()
    {
        $stack = new RequestStack();
        $stack->push(new UrlBoundaryRequest('/', '/'));
        $helper = new UrlHelper($stack);
        foreach (['mailto:user', '/a', '', '?q', '#x', "a\xff"] as $path) {
            self::assertSame('relative:'.$path, $helper->getRelativePath($path));
        }
        foreach (['//a', 'http://a', 'x?url=a://b'] as $path) {
            self::assertSame($path, $helper->getRelativePath($path));
        }
    }

    public function testReferenceAssignmentsTakeSnapshots()
    {
        $context = new class extends RequestContext {
            private string $value = 'host';

            public function &getHost(): string
            {
                return $this->value;
            }

            public function &getScheme(): string
            {
                $this->value = 'https';

                return $this->value;
            }

            public function getHttpsPort(): int
            {
                $this->value = 'other';

                return 443;
            }

            public function &getQueryString(): string
            {
                $this->value = 'query';

                return $this->value;
            }

            public function &getPathInfo(): string
            {
                $this->value = '/page';

                return $this->value;
            }

            public function getBaseUrl(): string
            {
                $this->value = 'changed';

                return '/root//';
            }
        };
        $helper = new UrlHelper(new RequestStack(), $context);

        self::assertSame('https://host/root///page?query#id', $helper->getAbsoluteUrl('#id'));
        self::assertSame('https://changed/root/asset', $helper->getAbsoluteUrl('asset'));
    }

    public function testFreshContextAndNoRetainedRequests()
    {
        $context = new class implements RequestContextAwareInterface {
            private RequestContext $context;

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context;
            }
        };
        $stack = new RequestStack();
        $helper = new UrlHelper($stack, $context);
        $context->setContext(new RequestContext(host: 'first'));
        self::assertSame('http://first/p', $helper->getAbsoluteUrl('/p'));
        $stack->push($request = new UrlBoundaryRequest('/dir/file', '/dir/file'));
        $weak = WeakReference::create($request);
        self::assertSame('host/base/dir/file', $helper->getAbsoluteUrl(''));
        $context->setContext(new RequestContext(host: 'last'));
        $stack->pop();
        unset($request);
        self::assertNull($weak->get());
        self::assertSame('http://last/p', $helper->getAbsoluteUrl('/p'));
    }

    public function testEmptyContextPathWarningAndRecovery()
    {
        $helper = new UrlHelper(new RequestStack(), new RequestContext('/base', path: ''));
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            self::assertSame('http://localhost/base/', $helper->getAbsoluteUrl(''));
            self::assertSame('http://localhost/base/#id', $helper->getAbsoluteUrl('#id'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Uninitialized string offset 0']], $warnings);
    }

    public function testRequestInputsAreReadOnEveryAccess()
    {
        $request = Request::create('https://one.test/a');
        $helper = new UrlHelper(new RequestStack([$request]));
        self::assertSame('https://one.test/img', $helper->getAbsoluteUrl('/img'));
        $request->headers->set('Host', 'TWO.test:8080');
        $request->server->set('HTTPS', 'OFF');
        self::assertSame('http://two.test:8080/img', $helper->getAbsoluteUrl('/img'));
        $request->headers->set('Host', 'THREE.test:443');
        $request->server->set('HTTPS', 'on');
        self::assertSame('https://three.test/dir/img', $helper->getAbsoluteUrl('dir/img'));
        $request->headers->remove('Host');
        $request->server->set('SERVER_NAME', 'four.test');
        self::assertSame('https://four.test/img', $helper->getAbsoluteUrl('/img'));
    }

    public function testInvalidHostAndRecoveryAfterWarmup()
    {
        $request = Request::create('https://good.test/a');
        $helper = new UrlHelper(new RequestStack([$request]));
        self::assertSame('https://good.test/img', $helper->getAbsoluteUrl('/img'));
        $request->headers->set('Host', 'bad host');
        try {
            $helper->getAbsoluteUrl('/img');
            self::fail('An invalid host must be rejected.');
        } catch (SuspiciousOperationException $e) {
            self::assertSame('Invalid Host "bad host".', $e->getMessage());
        }
        self::assertSame('https:///img', $helper->getAbsoluteUrl('/img'));
        $request->headers->set('Host', 'again.test');
        self::assertSame('https://again.test/img', $helper->getAbsoluteUrl('/img'));
    }

    public function testTrustedHostChangesTakeEffectImmediately()
    {
        $request = Request::create('https://other.test/path');
        $helper = new UrlHelper(new RequestStack([$request]));
        self::assertSame('https://other.test/x', $helper->getAbsoluteUrl('/x'));
        $previous = Request::getTrustedHosts();
        try {
            Request::setTrustedHosts(['^allowed\.test$']);
            $this->expectException(SuspiciousOperationException::class);
            $this->expectExceptionMessage('Untrusted Host "other.test".');
            $helper->getAbsoluteUrl('/x');
        } finally {
            Request::setTrustedHosts($previous);
        }
    }

    public function testProxyAndSubrequestHeadersAreNeverBypassed()
    {
        $request = Request::create('http://internal.test/path', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PREFIX' => '/site',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'proxy.test',
        ]);
        $helper = new UrlHelper(new RequestStack([$request]));
        $mask = Request::HEADER_X_FORWARDED_PREFIX | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO;
        self::assertSame('http://internal.test/path#x', $helper->getAbsoluteUrl('#x'));
        $trusted = Request::getTrustedProxies();
        $set = Request::getTrustedHeaderSet();
        try {
            Request::setTrustedProxies(['127.0.0.1'], $mask);
            self::assertSame('https://proxy.test/site/path#x', $helper->getAbsoluteUrl('#x'));
        } finally {
            Request::setTrustedProxies($trusted, $set);
        }
        $request->server->set(Request::SUB_REQUEST_TRUSTED_HEADER_SET, $mask);
        self::assertSame('https://proxy.test/site/path#x', $helper->getAbsoluteUrl('#x'));
        $request->server->remove(Request::SUB_REQUEST_TRUSTED_HEADER_SET);
        self::assertSame('http://internal.test/path#x', $helper->getAbsoluteUrl('#x'));
    }

    public function testContextWarmupDoesNotCacheValues()
    {
        $context = new RequestContext('/one', 'GET', 'first', 'https', 80, 443, '/x', 'old');
        $helper = new UrlHelper(new RequestStack(), $context);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('https://first/one/asset', $helper->getAbsoluteUrl('asset'));
            self::assertSame('https://first/one/x?old#f', $helper->getAbsoluteUrl('#f'));
        }
        $context->setHost('second')->setBaseUrl('/two')->setScheme('http')->setHttpPort(8000);
        $context->setPathInfo('relative')->setQueryString('0');
        self::assertSame('http://second:8000/two/relative#f', $helper->getAbsoluteUrl('#f'));
        self::assertSame('http://second:8000/two/relative?new', $helper->getAbsoluteUrl('?new'));
        self::assertSame('http://second:8000/static', $helper->getAbsoluteUrl('/static'));
        $context->setHost('');
        self::assertSame('/static', $helper->getAbsoluteUrl('/static'));
    }

    public function testLazyContextIsOnlyInitializedForLocalAbsolutePaths()
    {
        $calls = 0;
        $context = (new ReflectionClass(RequestContext::class))->newLazyGhost(static function (RequestContext $context) use (&$calls) {
            ++$calls;
            $context->__construct('/base', host: 'lazy.test');
        });
        $helper = new UrlHelper(new RequestStack(), $context);
        self::assertSame('//other', $helper->getAbsoluteUrl('//other'));
        self::assertSame('/x', $helper->getRelativePath('/x'));
        self::assertSame(0, $calls);
        self::assertSame('http://lazy.test/base/img', $helper->getAbsoluteUrl('img'));
        self::assertSame('http://lazy.test/base/img', $helper->getAbsoluteUrl('img'));
        self::assertSame(1, $calls);
    }

    public function testNetworkPathsDoNotResetPcreState()
    {
        $helper = new UrlHelper(new RequestStack());
        preg_match('//u', "\xff");
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        self::assertSame('//host', $helper->getAbsoluteUrl('//host'));
        self::assertSame('a://b', $helper->getAbsoluteUrl('a://b'));
        self::assertSame('tel:123', $helper->getRelativePath('tel:123'));
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        self::assertSame('tel:123', $helper->getAbsoluteUrl('tel:123'));
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }
}

final class UrlBoundaryRequest extends Request
{
    public function __construct(private string $info, private string $uri)
    {
    }

    public function getRequestUri(): string
    {
        return $this->uri;
    }

    public function getPathInfo(): string
    {
        return $this->info;
    }

    public function getBaseUrl(): string
    {
        return '/base';
    }

    public function getSchemeAndHttpHost(): string
    {
        return 'host';
    }

    public function getUriForPath(string $path): string
    {
        return 'uri:'.$path;
    }

    public function getRelativeUriForPath(string $path): string
    {
        return 'relative:'.$path;
    }
}
