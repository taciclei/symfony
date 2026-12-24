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
use Symfony\Component\Routing\RequestContext;

final class RequestContextNetworkTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], 0);
        Request::setTrustedHosts([]);
    }

    #[DataProvider('servers')]
    public function testHostSchemeAndPorts(array $server, array $expected)
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $context = new RequestContext(httpPort: 81, httpsPort: 444);
        self::assertSame($context, $context->fromRequest(new Request(server: $server + ['REQUEST_URI' => '/a?b=c', 'QUERY_STRING' => 'b=c'])));
        self::assertSame($expected, [$context->getHost(), $context->getScheme(), $context->getHttpPort(), $context->getHttpsPort()]);
        self::assertSame(['/a', 'b=c'], [$context->getPathInfo(), $context->getQueryString()]);
    }

    public static function servers(): iterable
    {
        yield 'plain' => [['HTTP_HOST' => 'Example.org:8080'], ['example.org', 'http', 8080, 444]];
        yield 'secure' => [['HTTP_HOST' => 'example.org', 'HTTPS' => 'on'], ['example.org', 'https', 81, 443]];
        yield 'numeric server port' => [['SERVER_NAME' => 'example.org', 'SERVER_PORT' => '82'], ['example.org', 'http', 82, 444]];
        yield 'no port' => [['SERVER_NAME' => 'example.org'], ['example.org', 'http', 81, 444]];
        $forwarded = ['HTTP_HOST' => 'internal', 'HTTP_X_FORWARDED_HOST' => 'example.org', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_PORT' => '8443'];
        yield 'trusted proxy' => [$forwarded + ['REMOTE_ADDR' => '10.0.0.1'], ['example.org', 'https', 81, 8443]];
        yield 'other client' => [$forwarded + ['REMOTE_ADDR' => '10.0.0.2'], ['internal', 'http', 80, 444]];
    }

    public function testSubclassesKeepTheirSettersAndAccessors()
    {
        $context = new class extends RequestContext {
            public function setHost(string $host): static
            {
                return parent::setHost('context.'.$host);
            }
        };
        $request = new class(server: ['HTTP_HOST' => 'example.org']) extends Request {
            public function getScheme(): string
            {
                return 'HTTPS';
            }
        };
        self::assertSame('context.example.org', $context->fromRequest($request)->getHost());
        self::assertSame('https', (new RequestContext())->fromRequest($request)->getScheme());
    }

    public function testAnUntrustedHostStopsBeforeTheHostChanges()
    {
        Request::setTrustedHosts(['^example\.org$']);
        $context = new RequestContext();
        try {
            $context->fromRequest(new Request(server: ['HTTP_HOST' => 'other.org:90', 'REQUEST_URI' => '/a', 'REQUEST_METHOD' => 'POST']));
            self::fail('The host must be refused.');
        } catch (SuspiciousOperationException $e) {
            self::assertSame('Untrusted Host "other.org".', $e->getMessage());
        }
        self::assertSame(['/a', 'POST', 'localhost', 80], [$context->getPathInfo(), $context->getMethod(), $context->getHost(), $context->getHttpPort()]);
    }
}
