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
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponsePrepareBoundaryTest extends TestCase
{
    public function testHeadKeepsHeaderSnapshotAndLengthBeforeVirtualSetter()
    {
        $response = new class('body', 200, ['Content-Length' => '9']) extends Response {
            public bool $replace = false;
            public array $frames = [];

            public function setContent(?string $content): static
            {
                if ($this->replace) {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    $this->headers->remove('Content-Length');
                    (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this, new ResponseHeaderBag(['X-New' => 'yes']));
                }

                return parent::setContent($content);
            }
        };
        $headers = $response->headers;
        $response->replace = true;
        self::assertSame($response, $response->prepare(Request::create('/', 'HEAD')));
        self::assertSame('9', $headers->get('Content-Length'));
        self::assertNull($response->headers->get('Content-Length'));
        self::assertSame('', $response->getContent());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_prepare', $response->frames, true));
    }

    #[DataProvider('provideLengths')]
    public function testHeadRestoresOnlyTruthyLength(?string $length)
    {
        $response = new class('body', 200, ['Content-Length' => $length]) extends Response {
            public bool $clear = false;

            public function setContent(?string $content): static
            {
                if ($this->clear) {
                    $this->headers->remove('Content-Length');
                }

                return parent::setContent($content);
            }
        };
        $response->clear = true;
        $response->prepare(Request::create('/', 'HEAD'));
        self::assertSame($length ?: null, $response->headers->get('Content-Length'));
    }

    public static function provideLengths(): array
    {
        return [[null], [''], ['0'], ['8']];
    }

    public function testContentTypeKeepsRepeatedReadsAndCharsetSnapshot()
    {
        $headers = new class extends ResponseHeaderBag {
            public int $reads = 0;
            public array $arguments = [];

            public function has(string $key): bool
            {
                return 'Content-Type' === $key || parent::has($key);
            }

            public function get(string $key, ?string $default = null): ?string
            {
                if ('Content-Type' === $key) {
                    $this->arguments[] = func_get_args();

                    return ["TEXT/\xff", null, "text/custom\x00"][$this->reads++];
                }

                return parent::get($key, $default);
            }
        };
        $response = new Response('', 200, $headers);
        $response->setCharset('0');
        $response->prepare(Request::create('/'));
        self::assertSame([["text/custom\x00; charset=utf-8"]], array_values(array_intersect_key($headers->all(), ['content-type' => true])));
        self::assertSame([['Content-Type'], ['Content-Type'], ['Content-Type']], $headers->arguments);
    }

    public function testInformationalShortCircuitClearsDefaultMimeType()
    {
        $original = ini_get('default_mimetype');
        try {
            ini_set('default_mimetype', 'application/test');
            $response = new class('body', 200, ['Content-Type' => 'text/plain', 'Content-Length' => '4']) extends Response {
                public function isInformational(): bool
                {
                    return true;
                }

                public function isEmpty(): bool
                {
                    throw new LogicException('The empty predicate must be skipped.');
                }
            };
            $response->prepare(Request::create('/'));
            self::assertSame('', ini_get('default_mimetype'));
            self::assertSame('', $response->getContent());
            self::assertFalse($response->headers->has('Content-Type'));
            self::assertFalse($response->headers->has('Content-Length'));
        } finally {
            ini_set('default_mimetype', $original);
        }
    }

    public function testSecureCookiesUseSnapshotAfterProtectedHookReplacesHeaders()
    {
        $response = new class extends Response {
            public array $frames = [];

            protected function ensureIEOverSSLCompatibility(Request $request): void
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this, new ResponseHeaderBag());
            }
        };
        $cookie = Cookie::create('session', 'value');
        $response->headers->setCookie($cookie);
        $response->prepare(Request::create('https://example.test/'));
        self::assertTrue($cookie->isSecure());
        self::assertSame([], $response->headers->getCookies());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_prepare', $response->frames, true));
    }

    public function testCookiesKeepMagicCallsArgumentsAndArrayOrder()
    {
        $calls = [];
        $cookie = new class($calls) {
            public function __construct(public array &$calls)
            {
            }

            public function __toString(): string
            {
                return 'cookie=value';
            }

            public function __call(string $name, array $arguments): void
            {
                $this->calls[] = [$name, $arguments];
            }
        };
        $headers = new class extends ResponseHeaderBag {
            public array $values;

            public function getCookies(string $format = self::COOKIES_FLAT): array
            {
                return $this->values;
            }
        };
        $headers->values = ['last' => $cookie, 4 => $cookie];
        (new Response('', 200, $headers))->prepare(Request::create('https://example.test/'));
        self::assertSame([['setSecureDefault', [true]], ['setSecureDefault', [true]]], $calls);
    }

    public function testInvalidCookieKeepsPhpErrorAfterEarlierMutation()
    {
        $cookie = Cookie::create('first', 'value');
        $headers = new class extends ResponseHeaderBag {
            public array $values;

            public function getCookies(string $format = self::COOKIES_FLAT): array
            {
                return $this->values;
            }
        };
        $headers->values = [$cookie, null];
        try {
            (new Response('', 200, $headers))->prepare(Request::create('https://example.test/'));
            self::fail('The invalid cookie must fail.');
        } catch (Error $error) {
            self::assertSame('Call to a member function setSecureDefault() on null', $error->getMessage());
        }
        self::assertTrue($cookie->isSecure());
    }

    public function testProtocolComparisonsKeepPhpLooseEquality()
    {
        $request = Request::create('/');
        $request->server->set('SERVER_PROTOCOL', true);
        $response = new class extends Response {
            public function getProtocolVersion(): string
            {
                return '1.00';
            }
        };
        $response->prepare($request);
        self::assertSame('1.0', (new ReflectionProperty(Response::class, 'version'))->getValue($response));
        self::assertSame('no-cache', $response->headers->get('pragma'));
        self::assertSame('-1', $response->headers->get('expires'));
    }

    #[DataProvider('provideUserAgents')]
    public function testDownloadCompatibilityKeepsPcreCaseRules(string $agent, bool $cache)
    {
        $response = new class('', 200, ['Content-Disposition' => 'ATTACHMENT', 'Cache-Control' => 'private']) extends Response {
            public function check(Request $request): void
            {
                $this->ensureIEOverSSLCompatibility($request);
            }
        };
        $request = Request::create('https://example.test/');
        $request->server->set('HTTP_USER_AGENT', $agent);
        $response->check($request);
        self::assertSame($cache, $response->headers->has('Cache-Control'));
    }

    public static function provideUserAgents(): array
    {
        return [['MSIE 8.0;', false], ['MSIE 9.0;', true], ['msie 11.0;', false], ['Other browser', true]];
    }

    public function testHeaderSnapshotIsReleasedBeforeExceptionReachesCaller()
    {
        $original = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $response = new class extends Response {
                public ?WeakReference $old = null;

                protected function ensureIEOverSSLCompatibility(Request $request): void
                {
                    $this->old = WeakReference::create($this->headers);
                    (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this, new ResponseHeaderBag());
                    throw new RuntimeException('Compatibility hook failed.');
                }
            };
            try {
                $response->prepare(Request::create('/'));
                self::fail('The protected hook must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Compatibility hook failed.', $error->getMessage());
                self::assertNull($response->old->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $original);
        }
    }

    public function testTemporarySetterResultStopsBeforeHeaderRemovalOnDestructorFailure()
    {
        $response = new class('body', 200, ['Content-Type' => 'text/plain', 'Content-Length' => '4']) extends Response {
            public bool $fail = false;
            public bool $temporary = false;

            public function setContent(?string $content): static
            {
                parent::setContent($content);
                if ($this->fail) {
                    $copy = clone $this;
                    $copy->temporary = true;

                    return $copy;
                }

                return $this;
            }

            public function __destruct()
            {
                if ($this->temporary) {
                    throw new RuntimeException('Setter result failed.');
                }
            }
        };
        $response->setStatusCode(204);
        $response->fail = true;
        try {
            $response->prepare(Request::create('/'));
            self::fail('The temporary setter result must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Setter result failed.', $error->getMessage());
        }
        self::assertSame('', $response->getContent());
        self::assertSame('text/plain', $response->headers->get('Content-Type'));
        self::assertSame('4', $response->headers->get('Content-Length'));
    }

    public function testCookieAssignmentFailureDoesNotRetainNextCookieInExceptionArguments()
    {
        $original = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $headers = new class extends ResponseHeaderBag {
                public bool $ready = false;
                public mixed $slot = null;
                public ?WeakReference $next = null;

                public function getCookies(string $format = self::COOKIES_FLAT): array
                {
                    if (!$this->ready) {
                        return [];
                    }
                    $this->slot = new class($this) {
                        public function __construct(private object $owner)
                        {
                        }

                        public function setSecureDefault(bool $secure): void
                        {
                            $this->owner->slot = null;
                        }

                        public function __destruct()
                        {
                            throw new RuntimeException('Previous cookie failed.');
                        }
                    };
                    $next = new stdClass();
                    $this->next = WeakReference::create($next);

                    return [&$this->slot, $next];
                }
            };
            $response = new class('', 200, $headers) extends Response {
                protected function ensureIEOverSSLCompatibility(Request $request): void
                {
                    $this->headers->ready = true;
                }
            };
            try {
                $response->prepare(Request::create('https://example.test/'));
                self::fail('Replacing the previous cookie must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Previous cookie failed.', $error->getMessage());
                self::assertNull($headers->next->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $original);
        }
    }

    public function testSafeContentKeepsVirtualVaryArgumentsAndExactValue()
    {
        $response = new class extends Response {
            public array $calls = [];
            public array $frames = [];

            public function setVary(string|array $headers, bool $replace = true): static
            {
                $this->calls[] = func_get_args();
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }
        };
        $response->setContentSafe();
        self::assertSame('safe', $response->headers->get('Preference-Applied'));
        $response->setContentSafe(false);
        self::assertNull($response->headers->get('Preference-Applied'));
        $response->headers->set('Preference-Applied', 'Safe');
        $response->setContentSafe(false);
        self::assertSame('Safe', $response->headers->get('Preference-Applied'));
        self::assertSame([['Prefer', false], ['Prefer', false], ['Prefer', false]], $response->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_safe', $response->frames, true));
    }
}
