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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class RequestProxyBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    public function testProxyConfigurationPreservesReferencesAndSentinelPriority()
    {
        $server = $_SERVER;
        try {
            $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
            $remote = 'REMOTE_ADDR';
            $proxies = ['first' => &$remote, 'second' => 'REMOTE_ADDR', 'lower' => 'private_ranges', 'upper' => 'PRIVATE_SUBNETS'];
            Request::setTrustedProxies($proxies, Request::HEADER_FORWARDED);
            self::assertSame('192.0.2.1', $remote);
            self::assertSame(['first' => '192.0.2.1', 'second' => 'REMOTE_ADDR', 'lower' => 'private_ranges', ...IpUtils::PRIVATE_RANGES], Request::getTrustedProxies());
            self::assertSame(Request::HEADER_FORWARDED, Request::getTrustedHeaderSet());
            unset($_SERVER['REMOTE_ADDR']);
            Request::setTrustedProxies(['a' => 'REMOTE_ADDR', 'b' => '198.51.100.1'], 0);
            self::assertSame(['198.51.100.1'], Request::getTrustedProxies());
        } finally {
            $_SERVER = $server;
        }
    }

    public function testConfigurationPublishesProxyListBeforeHeaderMask()
    {
        Request::setTrustedProxies([], 2);
        $seen = [];
        $old = new class($seen) {
            public function __construct(private array &$seen)
            {
            }

            public function __destruct()
            {
                $this->seen = [Request::getTrustedProxies(), Request::getTrustedHeaderSet(), array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function')];
            }
        };
        Request::setTrustedProxies([$old], 4);
        unset($old);
        Request::setTrustedProxies(['192.0.2.1'], 8);
        self::assertSame(['192.0.2.1'], $seen[0]);
        self::assertSame(4, $seen[1]);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_proxies', $seen[2], true));
    }

    public function testProxyConfigurationTemporaryDoesNotDelayDestructors()
    {
        $old = new class {
            public function __destruct()
            {
                Request::setTrustedProxies(['203.0.113.99'], 0);
            }
        };
        Request::setTrustedProxies([$old], 0);
        unset($old);
        $server = new class extends ServerBag {
            public function get(string $key, mixed $default = null): mixed
            {
                if ('REMOTE_ADDR' === $key && 2 === func_num_args()) {
                    Request::setTrustedProxies(['192.0.2.1'], 0);
                }

                return '192.0.2.1';
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertFalse($request->isFromTrustedProxy());
        self::assertSame(['203.0.113.99'], Request::getTrustedProxies());
    }

    public function testLocalSubrequestMaskShortCircuitsProxyMatching()
    {
        $server = new class(['REMOTE_ADDR' => '127.0.0.1', Request::SUB_REQUEST_TRUSTED_HEADER_SET => '0']) extends ServerBag {
            public array $calls = [];
            public array $frames = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->calls[] = func_get_args();
                $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

                return parent::get($key, $default);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertTrue($request->isFromTrustedProxy());
        self::assertSame([['REMOTE_ADDR'], [Request::SUB_REQUEST_TRUSTED_HEADER_SET]], $server->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_from_proxy', $server->frames, true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_subrequest_mask', $server->frames, true));
    }

    public function testClientAddressSnapshotPrecedesVirtualTrustCheck()
    {
        $request = new class([], [], [], [], [], ['REMOTE_ADDR' => '192.0.2.1']) extends Request {
            public array $frames = [];

            public function isFromTrustedProxy(): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->server->set('REMOTE_ADDR', '198.51.100.2');

                return false;
            }
        };
        self::assertSame(['192.0.2.1'], $request->getClientIps());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_client_ips', $request->frames, true));
    }

    public function testConflictingHeadersThrowOnceThenCacheSafeFallback()
    {
        Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_FOR);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_FORWARDED' => 'for=198.51.100.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.3']);
        try {
            $request->getClientIps();
            self::fail('Conflicting headers must fail.');
        } catch (ConflictingHeadersException $error) {
            self::assertSame('The request has both a trusted "FORWARDED" header and a trusted "X_FORWARDED_FOR" header, conflicting with each other. You should either configure your proxy to remove one of them, or configure your project to distrust the offending one.', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_trusted_values', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame(['0.0.0.0', '192.0.2.1'], $request->getClientIps());
        self::assertSame(['0.0.0.0', '192.0.2.1'], $request->getClientIps());
    }

    public function testTrustedCacheKeepsOriginalReadOrderAndAvoidsParsingOnHit()
    {
        Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_X_FORWARDED_PROTO);
        $headers = new class(['X-Forwarded-Proto' => 'https']) extends HeaderBag {
            public array $calls = [];
            public array $frames = [];

            public function get(string $key, ?string $default = null): ?string
            {
                $this->calls[] = ['get', ...func_get_args()];
                $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

                return parent::get($key, $default);
            }

            public function has(string $key): bool
            {
                $this->calls[] = ['has', ...func_get_args()];

                return parent::has($key);
            }
        };
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertTrue($request->isSecure());
        self::assertSame([['get', 'X_FORWARDED_PROTO'], ['get', 'FORWARDED'], ['has', 'X_FORWARDED_PROTO'], ['get', 'X_FORWARDED_PROTO']], $headers->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_trusted_values', $headers->frames, true));
        $headers->calls = [];
        self::assertTrue($request->isSecure());
        self::assertSame([['get', 'X_FORWARDED_PROTO'], ['get', 'FORWARDED']], $headers->calls);
        $headers->set('X-Forwarded-Proto', 'http');
        self::assertFalse($request->isSecure());
    }

    #[DataProvider('provideChains')]
    public function testAddressNormalizationAndOrdering(string $forwarded, array $proxies, array $expected)
    {
        Request::setTrustedProxies($proxies, Request::HEADER_X_FORWARDED_FOR);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_FORWARDED_FOR' => $forwarded]);
        self::assertSame($expected, $request->getClientIps());
    }

    public static function provideChains(): array
    {
        return [
            ['198.51.100.1:80, [2001:db8::2]:443, unknown', ['192.0.2.1'], ['2001:db8::2', '198.51.100.1']],
            ['[::ffff:198.51.100.1]:80, 203.0.113.2', ['192.0.2.1', '203.0.113.0/24'], ['::ffff:198.51.100.1']],
            ['198.51.100.1, 203.0.113.2', ['192.0.2.1', '198.51.100.1', '203.0.113.2'], ['198.51.100.1']],
            ["bad\0ip, 198.51.100.1", ['192.0.2.1'], ['198.51.100.1']],
            ['[2001:db8::2', ['192.0.2.1'], ['2001:db8::']],
            ['', ['192.0.2.1'], ['192.0.2.1']],
        ];
    }

    public function testForwardedPortFallbackCallsVirtualSecureMethod()
    {
        Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_FORWARDED);
        $request = new class([], [], [], [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_FORWARDED' => 'host="[2001:db8::1]"']) extends Request {
            public array $frames = [];

            public function isSecure(): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return true;
            }
        };
        self::assertSame(443, $request->getPort());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_trusted_values', $request->frames, true));
    }

    public function testSubrequestMaskOverridesGlobalPolicy()
    {
        Request::setTrustedProxies([], 0);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1', Request::SUB_REQUEST_TRUSTED_HEADER_SET => Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO, 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertSame(['198.51.100.1'], $request->getClientIps());
        self::assertTrue($request->isSecure());
    }
}
