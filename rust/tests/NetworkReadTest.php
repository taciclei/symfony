<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class NetworkReadTest extends TestCase
{
    private array $checked;

    protected function setUp(): void
    {
        $cache = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $this->checked = $cache->getValue();
        $cache->setValue(null, []);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        (new ReflectionProperty(IpUtils::class, 'checkedIps'))->setValue(null, $this->checked);
    }

    public function testServerReferencesAndHeaderChangesAreObservedOnEveryRead()
    {
        $remote = '192.0.2.1';
        $https = 'OFF';
        $protocol = 'HTTP/1.1';
        $request = new Request(server: [
            'REMOTE_ADDR' => &$remote,
            'HTTPS' => &$https,
            'SERVER_PROTOCOL' => &$protocol,
            'SERVER_PORT' => '0080',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.1',
            'HTTP_X_FORWARDED_HOST' => 'ignored.test',
            'HTTP_VIA' => '1.0 proxy.test',
        ]);
        self::assertFalse($request->isFromTrustedProxy());
        self::assertSame('http', $request->getScheme());
        self::assertSame('0080', $request->getPort());
        self::assertSame('HTTP/1.1', $request->getProtocolVersion());
        self::assertSame(['192.0.2.1'], $request->getClientIps());
        $remote = '2001:db8::1';
        $https = 'off ';
        $protocol = 'HTTP/2';
        $request->headers->set('Host', ['API.example.test:443', 'other.test']);
        self::assertTrue($request->isSecure());
        self::assertSame(443, $request->getPort());
        self::assertSame('https://api.example.test', $request->getSchemeAndHttpHost());
        self::assertSame('HTTP/2', $request->getProtocolVersion());
        self::assertSame('2001:db8::1', $request->getClientIp());
        $request->server->replace([]);
        $request->headers->remove('Host');
        self::assertNull($request->getPort());
        self::assertNull($request->getProtocolVersion());
        self::assertNull($request->getClientIp());
        self::assertSame([null], $request->getClientIps());
    }

    public function testPortsKeepTheirPhpTruthinessAndCanonicalSpelling()
    {
        $request = new Request(server: ['HTTPS' => 'on']);
        foreach ([
            ['Example.test:0', 443, 'example.test'],
            ['example.test:00', 0, 'example.test:0'],
            ['example.test:00443', 443, 'example.test'],
            ['LOCAL:00081', 81, 'local:81'],
            ['example.test:999999', 999999, 'example.test:999999'],
            ['[2001:DB8::1]', 443, '[2001:db8::1]'],
            ['[::1]:8443', 8443, '[::1]:8443'],
            ['[::ffff:192.0.2.5]:443', 443, '[::ffff:192.0.2.5]'],
            ['192.0.2.5:81', 81, '192.0.2.5:81'],
        ] as [$host, $port, $expected]) {
            $request->headers->set('Host', $host);
            self::assertSame($port, $request->getPort());
            self::assertSame($expected, $request->getHttpHost());
            self::assertSame('https://'.$expected, $request->getSchemeAndHttpHost());
        }
    }

    public function testProxyAndHostPoliciesRemainLiveOnAnExistingRequest()
    {
        $request = new Request(server: [
            'HTTP_HOST' => 'internal.example.test',
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'public.example.test',
            'HTTP_X_FORWARDED_PORT' => '8443',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
        ]);
        $rule = '192.0.2.10';
        Request::setTrustedProxies([&$rule], Request::HEADER_X_FORWARDED_TRAEFIK);
        self::assertTrue($request->isFromTrustedProxy());
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('https://public.example.test:8443', $request->getSchemeAndHttpHost());
            self::assertSame('203.0.113.5', $request->getClientIp());
            self::assertSame(['203.0.113.5'], $request->getClientIps());
        }
        $rule = '192.0.2.12';
        self::assertFalse($request->isFromTrustedProxy());
        self::assertSame('http://internal.example.test', $request->getSchemeAndHttpHost());
        self::assertSame('192.0.2.10', $request->getClientIp());
        Request::setTrustedProxies(['192.0.2.0/24'], Request::HEADER_X_FORWARDED_PROTO);
        self::assertSame('https://internal.example.test', $request->getSchemeAndHttpHost());
        $request->headers->set('X-Forwarded-Proto', 'http');
        self::assertSame('http', $request->getScheme());
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts(['^public\.example\.test$']);
        try {
            $request->getHttpHost();
            self::fail('The new trusted host policy must apply.');
        } catch (SuspiciousOperationException $e) {
            self::assertSame('Untrusted Host "internal.example.test".', $e->getMessage());
        }
        self::assertSame('', $request->getHost());
        Request::setTrustedHosts([]);
        self::assertSame('internal.example.test', $request->getHost());
    }

    public function testForwardedCacheKeysOrderAndCloneIsolation()
    {
        Request::setTrustedProxies(['192.0.2.7'], Request::HEADER_FORWARDED);
        $field = 'for=203.0.113.9;host="API.example.test:8443";proto=https';
        $request = new Request(server: ['REMOTE_ADDR' => '192.0.2.7', 'HTTP_FORWARDED' => $field]);
        self::assertTrue($request->isFromTrustedProxy());
        $cache = new ReflectionProperty(Request::class, 'trustedValuesCache');
        $clone = clone $request;
        self::assertSame('https://api.example.test:8443', $request->getSchemeAndHttpHost());
        $expected = [
            "8\0\0\0".$field => ['https'],
            "16\0\0\0".$field => ['0.0.0.0:8443'],
            "4\0\0\0".$field => ['API.example.test:8443'],
        ];
        self::assertSame($expected, $cache->getValue($request));
        self::assertSame([], $cache->getValue($clone));
        $copy = clone $request;
        $copy->headers->set('Forwarded', 'host="other.example.test:443";proto=https');
        self::assertSame('https://other.example.test', $copy->getSchemeAndHttpHost());
        self::assertSame($expected, $cache->getValue($request));
        self::assertSame('203.0.113.9', $request->getClientIp());
        $expected["2\0\0".'192.0.2.7'."\0".$field] = ['203.0.113.9'];
        self::assertSame($expected, $cache->getValue($request));
    }

    public function testAddingAConflictingHeaderAfterAWarmReadPreservesRecovery()
    {
        Request::setTrustedProxies(['192.0.2.7'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_PROTO);
        $request = new Request(server: ['REMOTE_ADDR' => '192.0.2.7', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertTrue($request->isFromTrustedProxy());
        self::assertTrue($request->isSecure());
        self::assertTrue($request->isSecure());
        $request->headers->set('Forwarded', 'proto=http');
        try {
            $request->getScheme();
            self::fail('A new Forwarded value must invalidate the previous key.');
        } catch (ConflictingHeadersException $e) {
            self::assertStringContainsString('conflicting with each other', $e->getMessage());
        }
        self::assertFalse($request->isSecure());
        $request->headers->remove('Forwarded');
        self::assertTrue($request->isSecure());
    }

    public function testSubrequestMaskIsPresentEvenWhenZeroOrNull()
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_PROTO);
        foreach ([0, null, Request::HEADER_X_FORWARDED_PROTO] as $mask) {
            $request = new Request(server: ['REMOTE_ADDR' => '127.0.0.1', Request::SUB_REQUEST_TRUSTED_HEADER_SET => $mask, 'HTTP_X_FORWARDED_PROTO' => 'https']);
            self::assertTrue($request->isFromTrustedProxy());
            self::assertSame((bool) $mask, $request->isSecure());
            $request->server->remove(Request::SUB_REQUEST_TRUSTED_HEADER_SET);
            self::assertFalse($request->isFromTrustedProxy());
            self::assertFalse($request->isSecure());
        }
    }

    public function testIpCacheOrderAndReferenceBindingsSurviveRepeatedChecks()
    {
        $cache = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $key = '192.0.2.15-192.0.2.15-v4';
        $hit = true;
        $cache->setValue(null, [$key => &$hit, 'other' => false]);
        Request::setTrustedProxies(['192.0.2.15'], 0);
        $request = new Request(server: ['REMOTE_ADDR' => '192.0.2.15']);
        self::assertTrue($request->isFromTrustedProxy());
        $hit = false;
        self::assertSame(['other' => false, $key => true], $cache->getValue());
        self::assertTrue($request->isFromTrustedProxy());
        $request->server->set('REMOTE_ADDR', '192.0.2.1');
        self::assertFalse($request->isFromTrustedProxy());
        self::assertFalse($request->isFromTrustedProxy());
        $request->server->set('REMOTE_ADDR', '192.0.2.15');
        self::assertTrue($request->isFromTrustedProxy());
        self::assertSame($key, array_key_last($cache->getValue()));
    }

    public function testLazyBagsInitializeInOrderAndCanInstallHostRestrictions()
    {
        $events = [];
        $request = new Request();
        $server = (new ReflectionClass(ServerBag::class))->newLazyGhost(static function (ServerBag $bag) use (&$events) {
            $events[] = 'server';
            $bag->__construct(['HTTPS' => 'on']);
        });
        $headers = (new ReflectionClass(HeaderBag::class))->newLazyProxy(static function () use (&$events) {
            $events[] = 'headers';
            Request::setTrustedHosts(['^other\.test$']);

            return new HeaderBag(['Host' => 'example.test']);
        });
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertTrue($request->isSecure());
        self::assertSame(['server'], $events);
        try {
            $request->getSchemeAndHttpHost();
            self::fail('The initializer installed a host restriction.');
        } catch (SuspiciousOperationException $e) {
            self::assertSame('Untrusted Host "example.test".', $e->getMessage());
        }
        self::assertSame(['server', 'headers'], $events);
    }

    public function testDerivedRequestKeepsVirtualNetworkReads()
    {
        $request = new class extends Request {
            public function isSecure(): bool
            {
                return true;
            }

            public function getHost(): string
            {
                return 'override.test';
            }
        };
        $request->headers->set('Host', 'direct.test:8443');
        self::assertSame('https://override.test:8443', $request->getSchemeAndHttpHost());
        self::assertSame('https', $request->getScheme());
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_network_read'));
        $actual = $native ? symfony_rust_network_read($request, 'secure') : $request->isSecure();
        self::assertSame($native ? $request : true, $actual);
    }
}
