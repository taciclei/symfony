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

final class ResponseFreshnessBoundaryTest extends TestCase
{
    #[DataProvider('provideAges')]
    public function testExplicitAgeKeepsIntegerCastAndSkipsDates(string $value, int $expected)
    {
        $response = new class('', 200, ['Age' => $value]) extends Response {
            public function getDate(): ?DateTimeImmutable
            {
                throw new LogicException('Dates must be skipped.');
            }
        };
        self::assertSame($expected, $response->getAge());
    }

    public static function provideAges(): array
    {
        return [['', 0], ['0', 0], ['-5', -5], ['1e3', 1000], ['not numeric', 0], ['9223372036854775808', \PHP_INT_MAX]];
    }

    public function testMaximumAgeReadsHeaderAgainAfterPresenceCheck()
    {
        $headers = new class extends ResponseHeaderBag {
            public ?Response $response = null;
            public array $frames = [];

            public function hasCacheControlDirective(string $key): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this->response, new ResponseHeaderBag(['Cache-Control' => 's-maxage=3']));

                return true;
            }
        };
        $response = new Response('', 200, $headers);
        $headers->response = $response;
        self::assertSame(3, $response->getMaxAge());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_max_age', $headers->frames, true));
    }

    public function testDateAgeClampsFutureTimestampAndUsesVirtualDate()
    {
        $response = new class extends Response {
            public array $frames = [];

            public function getDate(): ?DateTimeImmutable
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return new class extends DateTimeImmutable {
                    public function getTimestamp(): int
                    {
                        return \PHP_INT_MAX;
                    }
                };
            }
        };
        self::assertSame(0, $response->getAge());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_age', $response->frames, true));
    }

    public function testTemporaryDateIsReleasedBeforeExceptionReachesCaller()
    {
        $original = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $response = new class extends Response {
                public ?WeakReference $date = null;

                public function getDate(): ?DateTimeImmutable
                {
                    $date = new class extends DateTimeImmutable {
                        public function getTimestamp(): int
                        {
                            throw new RuntimeException('Timestamp failed.');
                        }
                    };
                    $this->date = WeakReference::create($date);

                    return $date;
                }
            };
            try {
                $response->getAge();
                self::fail('The timestamp must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Timestamp failed.', $error->getMessage());
                self::assertNull($response->date->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $original);
        }
    }

    #[DataProvider('provideExpiry')]
    public function testExpiryKeepsNullShortCircuitAndTimestampOrder(?int $expires, int $date, ?int $expected)
    {
        $response = new class extends Response {
            public ?int $expires;
            public int $date;
            public array $calls = [];

            public function getExpires(): ?DateTimeImmutable
            {
                $this->calls[] = 'expires';

                return null === $this->expires ? null : DateTimeImmutable::createFromTimestamp($this->expires);
            }

            public function getDate(): ?DateTimeImmutable
            {
                $this->calls[] = 'date';

                return DateTimeImmutable::createFromTimestamp($this->date);
            }
        };
        $response->expires = $expires;
        $response->date = $date;
        self::assertSame($expected, $response->getMaxAge());
        self::assertSame(null === $expires ? ['expires'] : ['expires', 'date'], $response->calls);
    }

    public static function provideExpiry(): array
    {
        return [[null, 100, null], [100, 100, 0], [100, 101, 0], [100, 50, 50]];
    }

    public function testTtlAdditionOverflowKeepsSetterTypeError()
    {
        $response = new class extends Response {
            public function getAge(): int
            {
                return \PHP_INT_MAX;
            }
        };
        foreach (['setTtl' => 'setSharedMaxAge', 'setClientTtl' => 'setMaxAge'] as $method => $setter) {
            try {
                $response->$method(1);
                self::fail('The overflow must fail.');
            } catch (TypeError $error) {
                self::assertStringContainsString($setter.'(): Argument #1 ($value) must be of type int, float given', $error->getMessage());
            }
        }
    }

    public function testNullableDateWritesKeepUtcCopyAndRemoval()
    {
        $date = new DateTime('2015-10-21 10:28:00', new DateTimeZone('+03:00'));
        $response = new Response();
        foreach (['setExpires' => 'Expires', 'setLastModified' => 'Last-Modified'] as $method => $header) {
            self::assertSame($response, $response->$method($date));
            self::assertSame('Wed, 21 Oct 2015 07:28:00 GMT', $response->headers->get($header));
            self::assertSame('+03:00', $date->getTimezone()->getName());
            $response->$method(null);
            self::assertNull($response->headers->get($header));
        }
    }

    public function testVaryTraversalRunsThroughNativeBoundary()
    {
        $headers = new class extends ResponseHeaderBag {
            public array $frames = [];

            public function all(?string $key = null): array
            {
                if ('Vary' === $key) {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                }

                return parent::all($key);
            }
        };
        $response = new Response('', 200, $headers);
        $response->setVary('Accept');
        self::assertSame(['Accept'], $response->getVary());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_vary', $headers->frames, true));
    }

    public function testNullableDateSelectionRunsThroughNativeBoundary()
    {
        $headers = new class extends ResponseHeaderBag {
            public array $frames = [];

            public function remove(string $key): void
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                parent::remove($key);
            }
        };
        $response = new Response('', 200, $headers);
        foreach (['setExpires', 'setLastModified'] as $method) {
            $response->$method(null);
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_date', $headers->frames, true));
        }
    }

    public function testVaryKeepsEmptyPiecesAndBinaryStrings()
    {
        $response = new Response();
        $response->setVary([" , Accept\t\xff,", 'Accept']);
        self::assertSame(['', 'Accept', "\xff", '', 'Accept'], $response->getVary());
    }

    public function testVaryKeepsPcreFailureUntilArrayMerge()
    {
        $response = new Response();
        $response->setVary('Accept, Encoding');
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            try {
                $response->getVary();
                self::fail('The failed split must reach array_merge.');
            } catch (TypeError $error) {
                self::assertStringContainsString('array_merge(): Argument #2 must be of type array, false given', $error->getMessage());
                self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }
}
