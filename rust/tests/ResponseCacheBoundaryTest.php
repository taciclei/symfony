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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponseCacheBoundaryTest extends TestCase
{
    #[DataProvider('provideCacheability')]
    public function testCacheabilityKeepsStatusSetAndVirtualShortCircuit(int $status, bool $cacheable)
    {
        $response = new class('', $status, ['Cache-Control' => 'public']) extends Response {
            public array $calls = [];
            public array $frames = [];

            public function isValidateable(): bool
            {
                $this->calls[] = 'validateable';
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return true;
            }

            public function isFresh(): bool
            {
                throw new LogicException('Freshness must be skipped.');
            }
        };
        self::assertSame($cacheable, $response->isCacheable());
        self::assertSame($cacheable ? ['validateable'] : [], $response->calls);
        if ($cacheable) {
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_cache_test', $response->frames, true));
        }
    }

    public static function provideCacheability(): array
    {
        return [[200, true], [203, true], [204, false], [300, true], [301, true], [302, true], [307, false], [308, true], [404, true], [410, true], [500, false]];
    }

    public function testPrivateDirectiveUsesTruthinessInsteadOfPresence()
    {
        $headers = new class extends ResponseHeaderBag {
            public function hasCacheControlDirective(string $key): bool
            {
                return 'private' === $key;
            }

            public function getCacheControlDirective(string $key): bool|string|null
            {
                return 'private' === $key ? '0' : null;
            }
        };
        $response = new Response('', 200, $headers);
        $headers->set('ETag', 'value');
        self::assertTrue($response->isCacheable());
    }

    public function testCacheOptionsValidateAllKeysBeforeCallingAnySetter()
    {
        $response = new class extends Response {
            public array $calls = [];

            public function setEtag(?string $etag, bool $weak = false): static
            {
                $this->calls[] = $etag;

                return $this;
            }
        };
        try {
            $response->setCache(['etag' => 'value', 3 => true, "bad\xff" => null]);
            self::fail('Unknown cache options must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame("Response does not support the following options: \"3\", \"bad\xff\".", $error->getMessage());
        }
        self::assertSame([], $response->calls);
    }

    public function testCacheOptionsKeepSetterOrderReferencesAndFinalPrivacyPrecedence()
    {
        $age = 10;
        $response = new class extends Response {
            public mixed $age;
            public array $calls = [];
            public array $frames = [];

            public function setEtag(?string $etag, bool $weak = false): static
            {
                $this->calls[] = ['etag', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->age = 25;

                return $this;
            }

            public function setMaxAge(int $value): static
            {
                $this->calls[] = ['max', func_get_args()];

                return parent::setMaxAge($value);
            }

            public function setPublic(): static
            {
                $this->calls[] = ['public', func_get_args()];

                return parent::setPublic();
            }

            public function setPrivate(): static
            {
                $this->calls[] = ['private', func_get_args()];

                return parent::setPrivate();
            }
        };
        $response->age = &$age;
        self::assertSame($response, $response->setCache(['private' => false, 'public' => false, 'max_age' => &$age, 'etag' => 123, 'last_modified' => null]));
        self::assertSame([['etag', ['123']], ['max', [25]], ['private', []], ['public', []]], $response->calls);
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_cache_options', $response->frames, true));
    }

    public function testCacheOptionsKeepEarlierWritesWhenLaterValueHasWrongType()
    {
        $response = new Response();
        try {
            $response->setCache(['etag' => 'first', 'max_age' => []]);
            self::fail('The invalid age must fail.');
        } catch (TypeError $error) {
            self::assertStringContainsString('setMaxAge(): Argument #1 ($value) must be of type int, array given', $error->getMessage());
        }
        self::assertSame('"first"', $response->getEtag());
        self::assertFalse($response->headers->hasCacheControlDirective('max-age'));
    }

    public function testExpireCapturesReceiverBeforeReadingMaximumAge()
    {
        $response = new class('', 200, ['Expires' => 'Wed, 21 Oct 2015 07:28:00 GMT']) extends Response {
            public array $frames = [];

            public function isFresh(): bool
            {
                return true;
            }

            public function getMaxAge(): ?int
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this, new ResponseHeaderBag(['Expires' => 'Thu, 22 Oct 2015 07:28:00 GMT']));

                return 42;
            }
        };
        $headers = $response->headers;
        $response->expire();
        self::assertSame('42', $headers->get('Age'));
        self::assertTrue($headers->has('Expires'));
        self::assertNull($response->headers->get('Age'));
        self::assertFalse($response->headers->has('Expires'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_cache_change', $response->frames, true));
    }

    #[DataProvider('provideTtl')]
    public function testTtlKeepsNullShortCircuitClampingAndOverflow(?int $maximum, int $age, ?int $expected, bool $overflow)
    {
        $response = new class extends Response {
            public ?int $maximum;
            public int $age;
            public int $reads = 0;
            public array $frames = [];

            public function getMaxAge(): ?int
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->maximum;
            }

            public function getAge(): int
            {
                ++$this->reads;

                return $this->age;
            }
        };
        $response->maximum = $maximum;
        $response->age = $age;
        try {
            $actual = $response->getTtl();
            self::assertFalse($overflow);
            self::assertSame($expected, $actual);
        } catch (TypeError $error) {
            self::assertTrue($overflow);
            self::assertStringContainsString('getTtl(): Return value must be of type ?int, float returned', $error->getMessage());
        }
        self::assertSame(null === $maximum ? 0 : 1, $response->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_ttl', $response->frames, true));
    }

    public static function provideTtl(): array
    {
        return [[null, 1, null, false], [0, 0, 0, false], [10, 11, 0, false], [10, -2, 12, false], [\PHP_INT_MAX, -1, null, true], [\PHP_INT_MIN, 1, 0, false]];
    }

    #[DataProvider('provideEtags')]
    public function testEtagKeepsLiteralPrefixAndBinaryBytes(?string $etag, bool $weak, ?string $expected)
    {
        $response = new Response();
        self::assertSame($response, $response->setEtag($etag, $weak));
        self::assertSame($expected, $response->getEtag());
    }

    public static function provideEtags(): array
    {
        return [[null, true, null], ['', false, '""'], ['"open', true, 'W/"open'], ['W/"tag"', false, '"W/"tag""'], ["raw\xff\0", true, "W/\"raw\xff\0\""]];
    }
}
