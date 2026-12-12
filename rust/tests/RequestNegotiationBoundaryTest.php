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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestNegotiationBoundaryTest extends TestCase
{
    #[DataProvider('provideAcceptHeaders')]
    public function testAcceptValuesKeepQualityOrderStringKeysAndCache(string $method, string $header)
    {
        $request = new Request();
        $headers = new class([$header => 'utf-8;q=0.8, 0;q=1, gzip;q=0.8, utf-8;q=0.9, 01;q=0']) extends HeaderBag {
            public array $frames = [];
            public int $reads = 0;

            public function get(string $key, ?string $default = null): ?string
            {
                ++$this->reads;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::get($key, $default);
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertSame(['0', 'utf-8', 'gzip', '01'], $request->$method());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_accept_values', $headers->frames, true));
        $headers->set($header, 'changed');
        self::assertSame(['0', 'utf-8', 'gzip', '01'], $request->$method());
        self::assertSame(1, $headers->reads);
        $request->initialize(server: ['HTTP_'.strtoupper(str_replace('-', '_', $header)) => 'changed']);
        self::assertSame(['changed'], $request->$method());
    }

    public static function provideAcceptHeaders(): array
    {
        return [['getCharsets', 'Accept-Charset'], ['getEncodings', 'Accept-Encoding'], ['getAcceptableContentTypes', 'Accept']];
    }

    #[DataProvider('provideSafeContent')]
    public function testSafeContentRequiresSecurityAndCachesBothOutcomes(bool $secure, string $prefer, bool $expected)
    {
        $request = new class([], [], [], [], [], ['HTTP_PREFER' => $prefer]) extends Request {
            public bool $secure;
            public int $calls = 0;
            public array $frames = [];

            public function isSecure(): bool
            {
                ++$this->calls;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->secure;
            }
        };
        $request->secure = $secure;
        self::assertSame($expected, $request->preferSafeContent());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_safe_content', $request->frames, true));
        $request->secure = !$secure;
        $request->headers->set('Prefer', $expected ? '' : 'safe');
        self::assertSame($expected, $request->preferSafeContent());
        self::assertSame(1, $request->calls);
        $request->initialize(server: ['HTTP_PREFER' => 'safe']);
        self::assertSame($expected, $request->preferSafeContent());
        self::assertSame(1, $request->calls);
    }

    public static function provideSafeContent(): array
    {
        return [[false, 'safe', false], [true, 'safe', true], [true, 'safe;q=0', true], [true, 'SAFE', false], [true, 'respond-async', false]];
    }

    public function testSafeContentShortCircuitDoesNotReadPreferHeader()
    {
        $request = new class extends Request {
            public function isSecure(): bool
            {
                return false;
            }
        };
        $headers = new class extends HeaderBag {
            public function get(string $key, ?string $default = null): ?string
            {
                throw new LogicException('Unexpected Prefer header read.');
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertFalse($request->preferSafeContent());
    }

    public function testSafeContentFailureLeavesCacheUninitialized()
    {
        $failure = new RuntimeException('Security lookup failed.');
        $request = new class($failure) extends Request {
            public function __construct(private RuntimeException $failure)
            {
                parent::__construct();
            }

            public function isSecure(): bool
            {
                throw $this->failure;
            }
        };
        try {
            $request->preferSafeContent();
            self::fail('The security lookup must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse((new ReflectionProperty(Request::class, 'isSafeContentPreferred'))->isInitialized($request));
    }

    #[DataProvider('provideNoCache')]
    public function testNoCacheKeepsHeaderReplacementAndShortCircuit(bool $directive, array $expectedCalls)
    {
        $request = new Request();
        $replacement = new HeaderBag(['Pragma' => 'no-cache']);
        $headers = new class($request, $replacement, $directive) extends HeaderBag {
            public array $calls = [];
            public array $frames = [];

            public function __construct(private Request $request, private HeaderBag $replacement, private bool $directive)
            {
                parent::__construct();
            }

            public function hasCacheControlDirective(string $key): bool
            {
                $this->calls[] = $key;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                (new ReflectionProperty(Request::class, 'headers'))->setRawValue($this->request, $this->replacement);

                return $this->directive;
            }

            public function get(string $key, ?string $default = null): ?string
            {
                throw new LogicException('The replaced headers must not be read.');
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertTrue($request->isNoCache());
        self::assertSame($expectedCalls, $headers->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_no_cache', $headers->frames, true));
    }

    public static function provideNoCache(): array
    {
        return [[true, ['no-cache']], [false, ['no-cache']]];
    }
}
