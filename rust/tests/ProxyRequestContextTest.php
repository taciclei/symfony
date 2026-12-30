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
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RequestContext;

final class ProxyRequestContextTest extends TestCase
{
    private const RANGES = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
    }

    #[DataProvider('peers')]
    public function testAPeerWithoutForwardedAddressIsTheClient(string $peer, string $client)
    {
        Request::setTrustedProxies(self::RANGES, Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        for ($i = 0; $i < 3; ++$i) {
            $request = self::request(['REMOTE_ADDR' => $peer]);
            self::assertSame($peer, $request->getClientIp());
            self::assertSame([$peer], $request->getClientIps());
            self::assertSame($peer, $request->getClientIp());
            $request->headers->set('X-Forwarded-For', '192.0.2.4, '.$peer);
            self::assertSame([$client], $request->getClientIps());
            $request->headers->remove('X-Forwarded-For');
            self::assertSame($peer, $request->getClientIp());
        }
    }

    public static function peers(): iterable
    {
        yield ['127.0.0.1', '192.0.2.4'];
        yield ['192.168.0.9', '192.0.2.4'];
        yield ['192.0.2.1', '192.0.2.1'];
        yield ['::1', '::1'];
    }

    #[DataProvider('prefixes')]
    public function testForwardedPrefixes(string $prefix, string $expected)
    {
        $request = self::request(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PREFIX' => $prefix, 'HTTP_FORWARDED' => 'for=192.0.2.4']);
        Request::setTrustedProxies(self::RANGES, Request::HEADER_X_FORWARDED_PREFIX);
        self::assertSame($expected.'/app.php', $request->getBaseUrl());
        self::assertSame($expected.'/app.php', $request->getBaseUrl());
        self::assertSame($expected.'/app.php', (new RequestContext())->fromRequest($request)->getBaseUrl());
        self::assertSame('http://example.org:81'.$expected.'/app.php/a?b=c', $request->getUri());
        $request->headers->remove('X-Forwarded-Prefix');
        self::assertSame('/app.php', $request->getBaseUrl());
        $request->headers->set('X-Forwarded-Prefix', '/late');
        self::assertSame('/late/app.php', $request->getBaseUrl());
        Request::setTrustedProxies(self::RANGES, Request::HEADER_X_FORWARDED_FOR);
        self::assertSame('/app.php', $request->getBaseUrl());
        Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_X_FORWARDED_PREFIX);
        self::assertSame('/app.php', $request->getBaseUrl());
    }

    public static function prefixes(): iterable
    {
        yield 'path' => ['/api', '/api'];
        yield 'final slashes' => ['/api/v1//', '/api/v1'];
        yield 'list' => [' /first , /second', '/first'];
        yield 'slash' => ['/', ''];
        yield 'empty' => ['', ''];
        yield 'relative' => ['api', ''];
        yield 'host' => ['//other.org/api', ''];
        yield 'space' => ['/a b', ''];
        yield 'tab' => ["/a\tb", ''];
        yield 'backslash' => ['/a\\b', ''];
        yield 'query' => ['/a?b', ''];
        yield 'fragment' => ['/a#b', ''];
        yield 'non-ASCII' => ['/é', '/é'];
        yield 'zero' => ['0', ''];
        yield 'long' => ['/'.str_repeat('a', 600), '/'.str_repeat('a', 600)];
    }

    public function testForwardedFieldsReachTheContext()
    {
        Request::setTrustedProxies(self::RANGES, Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $request = self::request(['REMOTE_ADDR' => '172.16.3.4', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        $context = new RequestContext();
        $read = static fn () => [($context->fromRequest($request))->getHost(), $context->getScheme(), $context->getHttpPort(), $context->getHttpsPort()];
        self::assertSame(['example.org', 'https', 80, 81], $read());
        $request->headers->set('X-Forwarded-Host', 'Public.example.org:8443');
        self::assertSame(['public.example.org', 'https', 80, 8443], $read());
        self::assertSame('https://public.example.org:8443', $request->getSchemeAndHttpHost());
        $request->headers->set('X-Forwarded-Port', '444');
        self::assertSame(['public.example.org', 'https', 80, 444], $read());
        $request->headers->set('X-Forwarded-Proto', 'http');
        self::assertSame(['public.example.org', 'http', 444, 444], $read());
        Request::setTrustedHosts(['^public\.example\.org$']);
        self::assertSame(['public.example.org', 'http', 444, 444], $read());
        self::assertSame('http://public.example.org:444', (clone $request)->getSchemeAndHttpHost());
    }

    public function testConflictingSourcesAreReportedOnce()
    {
        Request::setTrustedProxies(self::RANGES, Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_PROTO);
        $request = self::request(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http', 'HTTP_FORWARDED' => 'proto=https']);
        $context = new RequestContext('/before', host: 'before.org', httpPort: 85);
        try {
            $context->fromRequest($request);
            self::fail('The headers must be refused.');
        } catch (ConflictingHeadersException $e) {
            self::assertStringContainsString('has both a trusted "FORWARDED" header and a trusted "X_FORWARDED_PROTO" header', $e->getMessage());
        }
        self::assertSame(['/app.php', '/a', 'example.org', 'http', 85], [$context->getBaseUrl(), $context->getPathInfo(), $context->getHost(), $context->getScheme(), $context->getHttpPort()]);
        $context->fromRequest($request);
        self::assertSame(['example.org', 'http', 81], [$context->getHost(), $context->getScheme(), $context->getHttpPort()]);
    }

    public function testSubclassesReceiveEveryCallInOrder()
    {
        Request::setTrustedProxies(self::RANGES, Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PREFIX);
        $request = new class(server: self::server(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PREFIX' => '/api'])) extends Request {
            public array $calls = [];

            public function getHost(): string
            {
                $this->calls[] = 'host';

                return parent::getHost();
            }

            public function isFromTrustedProxy(): bool
            {
                $this->calls[] = 'trusted';

                return parent::isFromTrustedProxy();
            }
        };
        self::assertSame('/api/app.php', $request->getBaseUrl());
        self::assertSame(['trusted'], $request->calls);
        self::assertSame('example.org', (new RequestContext())->fromRequest($request)->getHost());
        self::assertSame(1, array_count_values($request->calls)['host']);
        self::assertSame(['trusted', 'trusted', 'host', 'trusted'], \array_slice($request->calls, 0, 4));
    }

    private static function request(array $server): Request
    {
        return new Request(server: self::server($server));
    }

    private static function server(array $server): array
    {
        return $server + ['HTTP_HOST' => 'example.org:81', 'REQUEST_URI' => '/app.php/a?b=c', 'QUERY_STRING' => 'b=c', 'SCRIPT_NAME' => '/app.php', 'SCRIPT_FILENAME' => '/srv/app.php'];
    }
}
