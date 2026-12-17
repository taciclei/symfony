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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\RequestContext;

final class UrlDispatchBoundaryTest extends TestCase
{
    public static function provideDirectories(): iterable
    {
        yield 'empty prefix' => ['', 'next', '/next'];
        yield 'without slash' => ['a', 'next', '/next'];
        yield 'root' => ['/', 'next', '/next'];
        yield 'leading slash' => ['/a', 'next', '/next'];
        yield 'path' => ['/a/b', 'next', '/a/next'];
        yield 'final slash' => ['/a/', 'next', '/a/next'];
        yield 'double slash' => ['/a//b', '../file', '/a//../file'];
        yield 'relative' => ['a/b', './x', 'a/./x'];
        yield 'zero' => ['0', '0', '/0'];
        yield 'bytes' => ["/\xff\0/file", "\xfe\0", "/\xff\0/\xfe\0"];
        yield 'long' => ['/'.str_repeat('d', 8192).'/item', str_repeat('x', 8192), '/'.str_repeat('d', 8192).'/'.str_repeat('x', 8192)];
    }

    #[DataProvider('provideDirectories')]
    public function testSiblingDispatchReadsTheLivePrefix(string $info, string $path, string $result)
    {
        $request = new class extends Request {
            public string $info = '/warm/item';
            public array $calls = [];

            public function getPathInfo(): string
            {
                $this->calls[] = 'path';

                return $this->info;
            }

            public function getUriForPath(string $path): string
            {
                $this->calls[] = 'uri';

                return $path;
            }
        };
        $helper = new UrlHelper(new RequestStack([$request]));
        self::assertSame('/warm/x', $helper->getAbsoluteUrl('x'));
        $request->info = $info;
        self::assertSame($result, $helper->getAbsoluteUrl($path));
        $request->info = '/after/';
        self::assertSame('/after/'.$path, $helper->getAbsoluteUrl($path));
        self::assertSame(['path', 'uri', 'path', 'uri', 'path', 'uri'], $request->calls);
    }

    public static function provideContexts(): iterable
    {
        yield 'empty path with query' => ['', '/x', 'a', '/x?a'];
        yield 'zero query' => ['#id', '/x', '0', '/x#id'];
        yield 'empty info' => ['#id', '', 'q=1', '/?q=1#id'];
        yield 'query' => ['?next', '/p', 'prev', '/p?next'];
        yield 'binary' => ["#\xff", "/\x00", "\xfe", "/\x00?\xfe#\xff"];
        yield 'long' => ['#id', '/'.str_repeat('a', 8192), 'q', '/'.str_repeat('a', 8192).'?q#id'];
    }

    #[DataProvider('provideContexts')]
    public function testContextBoundaries(string $path, string $info, string $query, string $result)
    {
        $context = new RequestContext('/base', host: 'first.test', path: $info, queryString: $query);
        $helper = new UrlHelper(new RequestStack(), $context);
        self::assertSame('http://first.test/base/warm', $helper->getAbsoluteUrl('warm'));
        $context->setScheme('https')->setHost('second.test')->setHttpsPort(8443);
        self::assertSame('https://second.test:8443/base'.$result, $helper->getAbsoluteUrl($path));
        $context->setBaseUrl('/other')->setHttpsPort(443);
        self::assertSame('https://second.test/other'.$result, $helper->getAbsoluteUrl($path));
    }

    public function testContextFieldReferencesAreReadAfterWarmup()
    {
        $context = new RequestContext('/api', host: 'first.test', path: '/p', queryString: 'q=first');
        $helper = new UrlHelper(new RequestStack(), $context);
        self::assertSame('http://first.test/api/p?q=first#id', $helper->getAbsoluteUrl('#id'));
        $fields = Closure::bind(static fn () => [&$context->host, &$context->queryString, &$context->httpPort], null, RequestContext::class)();
        $fields[0] = 'second.test';
        $fields[1] = 'q=second';
        $fields[2] = 8080;
        self::assertSame('http://second.test:8080/api/p?q=second#id', $helper->getAbsoluteUrl('#id'));
        $fields[1] = '0';
        self::assertSame('http://second.test:8080/api/p#id', $helper->getAbsoluteUrl('#id'));
        $fields[0] = '';
        self::assertSame('#id', $helper->getAbsoluteUrl('#id'));
    }

    public function testProxyContextReadsItsCurrentTarget()
    {
        $target = new RequestContext('/api', host: 'first.test');
        $calls = 0;
        $proxy = (new ReflectionClass(RequestContext::class))->newLazyProxy(static function () use ($target, &$calls) {
            ++$calls;

            return $target;
        });
        $stack = new RequestStack([Request::create('https://main.test/page')]);
        $helper = new UrlHelper($stack, $proxy);
        self::assertSame('https://main.test/a', $helper->getAbsoluteUrl('/a'));
        self::assertSame(0, $calls);
        $stack->pop();
        self::assertSame('http://first.test/api/a', $helper->getAbsoluteUrl('a'));
        $target->setHost('second.test')->setScheme('https')->setPathInfo('/item');
        self::assertSame('https://second.test/api/item#id', $helper->getAbsoluteUrl('#id'));
        self::assertSame(1, $calls);
    }

    public function testUninitializedFieldsAreOnlyReadWhenNeeded()
    {
        $context = (new ReflectionClass(RequestContext::class))->newInstanceWithoutConstructor();
        $context->setHost('example.test')->setScheme('http')->setHttpPort(80);
        $helper = new UrlHelper(new RequestStack(), $context);
        self::assertSame('http://example.test/x', $helper->getAbsoluteUrl('/x'));
        try {
            $helper->getAbsoluteUrl('x');
            self::fail('An uninitialized base URL was read.');
        } catch (Error $e) {
            self::assertStringContainsString('::$baseUrl', $e->getMessage());
        }
        $context->setBaseUrl('/now');
        self::assertSame('http://example.test/now/x', $helper->getAbsoluteUrl('x'));
        $context->setPathInfo('/here');
        self::assertSame('http://example.test/now/here?q', $helper->getAbsoluteUrl('?q'));
    }

    public function testReentrantMainRequestCanChangeDuringPathResolution()
    {
        $stack = new class extends RequestStack {
            public ?Request $main;
            public int $calls = 0;

            public function &getMainRequest(): ?Request
            {
                ++$this->calls;

                return $this->main;
            }
        };
        $helper = new UrlHelper($stack, new RequestContext('/ctx', host: 'ctx.test'));
        $stack->main = new class($stack, $helper) extends Request {
            public function __construct(private RequestStack $stack, private UrlHelper $helper)
            {
            }

            public function getPathInfo(): string
            {
                $this->stack->main = null;

                return $this->helper->getAbsoluteUrl('nested');
            }

            public function getUriForPath(string $path): string
            {
                return 'outer:'.$path;
            }
        };
        $weak = WeakReference::create($stack->main);
        self::assertSame('outer:http://ctx.test/ctx/file', $helper->getAbsoluteUrl('file'));
        self::assertNull($weak->get());
        self::assertSame('http://ctx.test/ctx/file', $helper->getAbsoluteUrl('file'));
        self::assertSame(3, $stack->calls);
    }

    public function testGetterFailureAndReferenceReturnDoNotLeakIntoNextCall()
    {
        $stack = new class extends RequestStack {
            public ?Request $main = null;

            public function getMainRequest(): ?Request
            {
                return $this->main;
            }
        };
        $request = $stack->main = new class extends Request {
            public string $result = 'first';
            public ?Throwable $exception = null;

            public function &getRelativeUriForPath(string $path): string
            {
                if ($this->exception) {
                    throw $this->exception;
                }

                return $this->result;
            }
        };
        $helper = new UrlHelper($stack);
        $first = $helper->getRelativePath('/one');
        $request->exception = new LogicException('Failed to resolve path.');
        try {
            $helper->getRelativePath('/two');
            self::fail('Expected the getter to throw.');
        } catch (Throwable $e) {
            self::assertSame($request->exception, $e);
        }
        $request->exception = null;
        $request->result = 'second';
        self::assertSame('first', $first);
        self::assertSame('second', $helper->getRelativePath('/three'));
        $stack->main = null;
        self::assertSame('/four', $helper->getRelativePath('/four'));
    }
}
