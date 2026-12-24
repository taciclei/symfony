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
use Symfony\Component\HttpFoundation\ServerBag;

final class RequestNetworkBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
    }

    #[DataProvider('provideSecureValues')]
    public function testSecureServerValuesRetainPhpTruthiness(mixed $value, bool $expected)
    {
        $request = new class([], [], [], [], [], ['HTTPS' => $value]) extends Request {
            public array $frames = [];

            public function isFromTrustedProxy(): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return false;
            }
        };
        self::assertSame($expected, $request->isSecure());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_secure', $request->frames, true));
    }

    public static function provideSecureValues(): array
    {
        return [[null, false], [false, false], [0, false], ['0', false], ['', false], ['OFF', false], ['off ', true], ["off\0", true], [[], false], [[1], true], [new stdClass(), true]];
    }

    public function testSecureTemporaryIsReleasedBeforeReturning()
    {
        $seen = [];
        $server = new class($seen) extends ServerBag {
            public function __construct(private array &$seen)
            {
                parent::__construct();
            }

            public function get(string $key, mixed $default = null): mixed
            {
                if ('HTTPS' !== $key) {
                    return parent::get($key, $default);
                }

                return new class($this->seen) {
                    public function __construct(private array &$seen)
                    {
                    }

                    public function __destruct()
                    {
                        $this->seen[] = 'released';
                    }
                };
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertTrue($request->isSecure());
        self::assertSame(['released'], $seen);
    }

    public function testHostConversionReleasesItsTemporaryBeforeTrustValidation()
    {
        $server = new class extends ServerBag {
            public function get(string $key, mixed $default = null): mixed
            {
                if ('SERVER_NAME' !== $key) {
                    return parent::get($key, $default);
                }

                return new class implements Stringable {
                    public function __toString(): string
                    {
                        return 'good.test';
                    }

                    public function __destruct()
                    {
                        Request::setTrustedHosts(['^other[.]test$']);
                    }
                };
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        $this->expectException(SuspiciousOperationException::class);
        $this->expectExceptionMessage('Untrusted Host "good.test".');
        $request->getHost();
    }

    public function testPortRepeatsVirtualTrustCheckBeforeReadingHost()
    {
        $request = new class([], [], [], [], [], ['HTTP_HOST' => 'ignored:80', 'HTTP_X_FORWARDED_HOST' => '[2001:db8::1]:8443']) extends Request {
            public int $calls = 0;
            public array $frames = [];

            public function isFromTrustedProxy(): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 2 === ++$this->calls;
            }
        };
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_HOST);
        self::assertSame(8443, $request->getPort());
        self::assertSame(2, $request->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_port', $request->frames, true));
    }

    #[DataProvider('providePorts')]
    public function testPortParsingKeepsPhpIntegerConversion(string $host, bool $secure, int $expected)
    {
        $request = new Request([], [], [], [], [], ['HTTP_HOST' => $host, 'HTTPS' => $secure]);
        self::assertSame($expected, $request->getPort());
    }

    public static function providePorts(): array
    {
        return [['example:0', false, 80], ['example:00', false, 0], ['example:1e2', false, 100], ['example:+81tail', false, 81], ['example:bad', false, 0], ['[::1]', true, 443], ['[::1]:8443', false, 8443], ["example:80\xff", false, 80]];
    }

    public function testDefaultPortDereferencesVirtualSchemeReturn()
    {
        $request = new class([], [], [], [], [], ['HTTP_HOST' => 'example.test']) extends Request {
            private string $scheme = 'https';

            public function &getScheme(): string
            {
                return $this->scheme;
            }
        };
        self::assertSame(443, $request->getPort());
    }

    public function testHostReadsFallbackBagsInOrderAndUsesNativePolicy()
    {
        $calls = [];
        $server = new class($calls) extends ServerBag {
            public function __construct(private array &$calls)
            {
                parent::__construct();
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->calls[] = func_get_args();

                return 'SERVER_ADDR' === $key ? " \tEXAMPLE.COM:8080\r\n" : null;
            }
        };
        $request = new class extends Request {
            public array $frames = [];

            public function isFromTrustedProxy(): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return false;
            }
        };
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('example.com', $request->getHost());
        self::assertSame([['SERVER_NAME'], ['SERVER_ADDR', '']], $calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_host', $request->frames, true));
    }

    #[DataProvider('provideInvalidHosts')]
    public function testHostFailureStateSurvivesRepeatedReads(string $host, array $patterns, string $message)
    {
        Request::setTrustedHosts($patterns);
        $request = new Request([], [], [], [], [], ['HTTP_HOST' => $host]);
        try {
            $request->getHost();
            self::fail('Invalid host must fail.');
        } catch (SuspiciousOperationException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_host', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame('', $request->getHost());
        $request->headers->set('Host', 'good.test');
        self::assertSame('good.test', $request->getHost());
    }

    public static function provideInvalidHosts(): array
    {
        return [["bad\xffhost", [], "Invalid Host \"bad\xffhost\"."], ['bad.test', ['^good\\.test$'], 'Untrusted Host "bad.test".']];
    }

    public function testSchemeAndHttpHostKeepVirtualOrderAndLoosePortComparison()
    {
        $request = new class extends Request {
            public array $calls = [];
            public array $frames = [];

            public function getScheme(): string
            {
                $this->calls[] = ['scheme', func_num_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'https';
            }

            public function getPort(): int|string|null
            {
                $this->calls[] = ['port', func_num_args()];

                return '0443';
            }

            public function getHost(): string
            {
                $this->calls[] = ['host', func_num_args()];

                return 'example.test';
            }
        };
        self::assertSame('example.test', $request->getHttpHost());
        self::assertSame([['scheme', 0], ['port', 0], ['host', 0]], $request->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_http_host', $request->frames, true));
    }

    public function testProtocolVersionKeepsViaGrammarAndNativeSelection()
    {
        $request = new class([], [], [], [], [], ['HTTP_VIA' => 'HTTP/2.0 proxy, 1.1 other', 'SERVER_PROTOCOL' => 'HTTP/1.1']) extends Request {
            public array $frames = [];

            public function isFromTrustedProxy(): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return true;
            }
        };
        self::assertSame('HTTP/2.0', $request->getProtocolVersion());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_protocol', $request->frames, true));
        $request->headers->set('Via', '2.0x');
        self::assertSame('HTTP/1.1', $request->getProtocolVersion());
    }
}
