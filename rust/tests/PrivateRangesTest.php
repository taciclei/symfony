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
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

final class PrivateRangesTest extends TestCase
{
    private ReflectionProperty $cache;
    private array $previous;

    protected function setUp(): void
    {
        $this->cache = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $this->previous = $this->cache->getValue();
        $this->cache->setValue(null, []);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        $this->cache->setValue(null, $this->previous);
    }

    public function testColdAndWarmDecisionsKeepTheOriginalCacheOrder()
    {
        Request::setTrustedProxies(['private_ranges'], Request::HEADER_X_FORWARDED_FOR);
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'];
        $peer = ['10.0.0.1-127.0.0.0/8-v4' => false, '10.0.0.1-10.0.0.0/8-v4' => true];
        $client = [];
        foreach (IpUtils::PRIVATE_RANGES as $range) {
            $client['203.0.113.7-'.$range.'-v4'] = false;
        }
        $request = new Request(server: $server);
        self::assertTrue($request->isFromTrustedProxy());
        self::assertSame($peer, $this->cache->getValue());
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['203.0.113.7'], $request->getClientIps());
            self::assertSame($client + $peer, $this->cache->getValue());
            $request = new Request(server: $server);
        }
        self::assertFalse(IpUtils::checkIp4('203.0.113.7', '127.0.0.0/8'));
        self::assertSame('203.0.113.7-127.0.0.0/8-v4', array_key_last($this->cache->getValue()));
        self::assertSame('203.0.113.7', $request->getClientIp());
        self::assertSame($client + $peer, $this->cache->getValue());
    }

    #[DataProvider('providePeers')]
    public function testTheAddressFamilySelectsTheRules(string $peer, bool $trusted, array $entries)
    {
        Request::setTrustedProxies(['PRIVATE_SUBNETS'], 0);
        $request = new Request(server: ['REMOTE_ADDR' => $peer]);
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame($trusted, $request->isFromTrustedProxy());
            self::assertCount(count($entries) ?: count(IpUtils::PRIVATE_RANGES), $this->cache->getValue());
            self::assertSame($entries, $entries ? array_keys($this->cache->getValue()) : []);
        }
    }

    public static function providePeers(): array
    {
        return [
            'mapped' => ['::ffff:10.0.0.1', true, ['::ffff:10.0.0.1-127.0.0.0/8-v6', '10.0.0.1-127.0.0.0/8-v4', '::ffff:10.0.0.1-10.0.0.0/8-v6', '10.0.0.1-10.0.0.0/8-v4']],
            'loopback' => ['127.0.0.1', true, ['127.0.0.1-127.0.0.0/8-v4']],
            'unique local' => ['fd00::1', true, array_map(static fn ($range) => 'fd00::1-'.$range.'-v6', array_slice(IpUtils::PRIVATE_RANGES, 0, 8))],
            'public IPv4' => ['172.32.0.1', false, []],
            'public IPv6' => ['2001:db8::1', false, []],
            'leading zero' => ['010.0.0.1', false, []],
            'scoped' => ['fe80::1%eth0', false, []],
            'missing' => ['', false, []],
        ];
    }

    #[DataProvider('provideChains')]
    public function testProxyChains(array $headers, array $clients, string $url)
    {
        Request::setTrustedProxies(['private_ranges'], isset($headers['HTTP_FORWARDED']) ? Request::HEADER_FORWARDED : Request::HEADER_X_FORWARDED_TRAEFIK);
        $request = new Request(server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_HOST' => 'internal.test'] + $headers);
        self::assertSame($clients, $request->getClientIps());
        self::assertSame($clients[0], $request->getClientIp());
        self::assertSame($url, $request->getUri());
        self::assertSame($clients, $request->getClientIps());
    }

    public static function provideChains(): array
    {
        return [
            'no header' => [[], ['10.0.0.1'], 'http://internal.test/'],
            'only proxies' => [['HTTP_X_FORWARDED_FOR' => '192.168.0.9, fd00::3'], ['192.168.0.9'], 'http://internal.test/'],
            'two clients' => [['HTTP_X_FORWARDED_FOR' => '198.51.100.1, [2001:db8::2]:443, unknown, 203.0.113.5:80, 10.9.9.9'], ['203.0.113.5', '2001:db8::2', '198.51.100.1'], 'http://internal.test/'],
            'empty' => [['HTTP_X_FORWARDED_FOR' => ''], ['10.0.0.1'], 'http://internal.test/'],
            'first host and port' => [['HTTP_X_FORWARDED_HOST' => 'a.test, b.test', 'HTTP_X_FORWARDED_PORT' => '8443, 80', 'HTTP_X_FORWARDED_PROTO' => 'https, http'], ['10.0.0.1'], 'https://a.test:8443/'],
            'prefix' => [['HTTP_X_FORWARDED_PREFIX' => '/app/, /other'], ['10.0.0.1'], 'http://internal.test/app/'],
            'invalid prefix' => [['HTTP_X_FORWARDED_PREFIX' => '//evil.test'], ['10.0.0.1'], 'http://internal.test/'],
            'Forwarded chain' => [['HTTP_FORWARDED' => 'for=203.0.113.5;proto=https;host="a.test:8443", for="[fd00::2]:44";by=10.0.0.1'], ['203.0.113.5'], 'https://a.test:8443/'],
            'Forwarded names in any case' => [['HTTP_FORWARDED' => 'For=203.0.113.5;PROTO=https;Host=a.test'], ['203.0.113.5'], 'https://a.test/'],
            'Forwarded default port' => [['HTTP_FORWARDED' => 'for=203.0.113.5;proto=https;host=a.test'], ['203.0.113.5'], 'https://a.test/'],
            'Forwarded without a client' => [['HTTP_FORWARDED' => 'proto=https'], ['10.0.0.1'], 'https://internal.test/'],
            'Forwarded with an escape' => [['HTTP_FORWARDED' => 'for="203.0.113\.5";proto=https'], ['203.0.113.5'], 'https://internal.test/'],
        ];
    }

    public function testBothHeadersMustAgreeAfterFiltering()
    {
        Request::setTrustedProxies(['private_ranges'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_FOR);
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5, 10.0.0.2', 'HTTP_FORWARDED' => 'for=203.0.113.5'];
        self::assertSame(['203.0.113.5'], (new Request(server: $server))->getClientIps());
        $request = new Request(server: ['HTTP_FORWARDED' => 'for=203.0.113.6'] + $server);
        try {
            $request->getClientIps();
            self::fail('Different clients must conflict.');
        } catch (ConflictingHeadersException) {
        }
        self::assertSame(['0.0.0.0', '10.0.0.1'], $request->getClientIps());
    }

    public function testPruningPrecedesTheInsertionThatExceedsTheLimit()
    {
        $entries = [];
        for ($i = 0; $i < 1000; ++$i) {
            $entries["old-$i"] = false;
        }
        $this->cache->setValue(null, $entries);
        self::assertTrue(IpUtils::checkIp('10.0.0.1', ['192.168.0.0/16', '10.0.0.0/8']));
        $cache = $this->cache->getValue();
        self::assertCount(502, $cache);
        self::assertSame('old-500', array_key_first($cache));
        self::assertSame(['10.0.0.1-192.168.0.0/16-v4' => false, '10.0.0.1-10.0.0.0/8-v4' => true], array_slice($cache, -2));
        self::assertCount(1000, $entries);
    }

    public function testAStoredDecisionStillPrecedesTheComputedOne()
    {
        $this->cache->setValue(null, ['10.0.0.1-10.0.0.0/8-v4' => false, 'other' => true]);
        self::assertTrue(IpUtils::checkIp('10.0.0.1', ['10.0.0.0/8', '10.0.0.1']));
        self::assertSame(['other' => true, '10.0.0.1-10.0.0.0/8-v4' => false, '10.0.0.1-10.0.0.1-v4' => true], $this->cache->getValue());
    }

    public function testOrdinaryChecksRunWithoutCallbacks()
    {
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_ip_match'));
        $conversion = new class implements Stringable {
            public function __toString(): string
            {
                throw new LogicException('The conversion belongs to PHP.');
            }
        };
        foreach ([
            ['10.0.0.1', IpUtils::PRIVATE_RANGES, 0, true],
            ['8.8.8.8', IpUtils::PRIVATE_RANGES, 0, false],
            ['::ffff:10.0.0.1', '10.0.0.0/8', 0, true],
            ['::ffff:10.0.0.1', '10.0.0.0/8', 6, false],
            ['10.0.0.1', [$conversion], 0, null],
        ] as [$address, $rules, $family, $expected]) {
            self::assertSame($expected, $native ? symfony_rust_ip_match($address, $rules, $family) : $expected);
        }
        $request = new Request(server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.2', 'HTTP_X_FORWARDED_PREFIX' => '/app']);
        foreach ([
            [Request::HEADER_X_FORWARDED_FOR, 'trusted', true],
            [Request::HEADER_X_FORWARDED_FOR, 'clients', ['203.0.113.7']],
            [Request::HEADER_X_FORWARDED_FOR, 'prefix', false],
            [Request::HEADER_X_FORWARDED_PREFIX, 'prefix', $request],
        ] as [$mask, $key, $expected]) {
            Request::setTrustedProxies(['private_ranges'], $mask);
            self::assertSame($expected, $native ? symfony_rust_network_read($request, $key) : $expected);
        }
    }
}
