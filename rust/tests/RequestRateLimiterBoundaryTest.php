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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;

final class RequestRateLimiterBoundaryTest extends TestCase
{
    #[DataProvider('provideLimits')]
    public function testSelectsTheStrictestInstance(array $left, array $right, bool $takeRight): void
    {
        $first = $this->limit(...$left);
        $second = $this->limit(...$right);
        $limiter = $this->chain([$this->source($first), $this->source($second)]);
        $expected = $takeRight ? $second : $first;
        self::assertSame($expected, $limiter->consume(new Request()));
        self::assertSame($expected, $limiter->peek(new Request()));
        self::assertSame($takeRight, extension_loaded('symfony_rust') ? symfony_rust_rate_limit_pick($first, $second) : $expected === $second);
    }

    public static function provideLimits(): iterable
    {
        yield 'retain denial' => [[false, 10, 1], [true, 0, 3], false];
        yield 'prefer denial' => [[true, 0, 3], [false, 10, 1], true];
        yield 'lower remaining' => [[true, 10, 4], [true, 5, 1], true];
        yield 'denials' => [[false, -2, 1], [false, -1, 4], false];
        yield 'integer range' => [[false, \PHP_INT_MAX, 3], [false, \PHP_INT_MIN, 1], true];
        yield 'later retry' => [[true, 2, 1], [true, 2, 2], true];
        yield 'earlier retry' => [[false, 0, 3], [false, 0, 2], false];
        yield 'stable equality' => [[true, 1, 2], [true, 1, 2], false];
    }

    public function testLatestResetComesFromEveryLimiterEvenAfterDenial(): void
    {
        $rejected = $this->limit(false, 3, 5, 7);
        $latest = $this->limit(true, 0, 1, 12);
        $last = $this->limit(false, 9, 2, 10);
        $limiter = $this->chain([$this->source($rejected), $this->source($latest), $this->source($last)]);
        $selected = $limiter->peek(new Request());

        self::assertNotSame($rejected, $selected);
        self::assertFalse($selected->isAccepted());
        self::assertSame(3, $selected->getRemainingTokens());
        self::assertSame(29, $selected->getLimit());
        self::assertSame($rejected->getRetryAfter(), $selected->getRetryAfter());
        self::assertSame($latest->getResetAt(), $selected->getResetAt());
    }

    public function testEqualResetInstantsKeepTheWinningObject(): void
    {
        $earlier = new DateTimeImmutable('2026-01-02T00:00:00.000001Z');
        $later = new DateTimeImmutable('2026-01-02T00:00:00.000002Z');
        $first = new RateLimit(1, $earlier, true, 10, $earlier);
        $second = new RateLimit(1, $later, true, 10, $earlier->setTimezone(new DateTimeZone('Indian/Antananarivo')));
        self::assertSame($second, $this->chain([$this->source($first), $this->source($second)])->consume(new Request()));
    }

    public function testReferencesAreReadInOrderDuringConsumePeekAndReset(): void
    {
        $log = [];
        $request = new Request();
        $first = new class($this->limit(true, 8, 1), $log) {
            public function __construct(private RateLimit $limit, private array &$log)
            {
            }

            public function consume(int $tokens): RateLimit
            {
                $this->log[] = ['consume', $tokens];

                return $this->limit;
            }

            public function reset(): void
            {
                $this->log[] = ['reset'];
            }
        };
        $second = $this->source($this->limit(false, 5, 1));
        $limiter = $this->chain(['left' => $first, 7 => &$second]);
        self::assertFalse($limiter->consume($request)->isAccepted());
        $second = $first;
        self::assertTrue($limiter->peek($request)->isAccepted());
        $limiter->reset($request);
        self::assertSame([['consume', 1], ['consume', 0], ['consume', 0], ['reset'], ['reset']], $log);
    }

    public function testVirtualGettersAreInvokedInOrderAndMayChangeTheirAnswers(): void
    {
        $first = new class(3, new DateTimeImmutable('@9'), true, 9) extends RateLimit {
            public array $calls = [];
            private int $reads = 0;

            public function isAccepted(): bool
            {
                $this->calls[] = 'accepted';

                return 1 === ++$this->reads;
            }

            public function getResetAt(): ?DateTimeImmutable
            {
                $this->calls[] = 'reset';

                return null;
            }
        };
        $second = $this->limit(false, 1, 1);
        $limiter = $this->chain([$this->source($first), $this->source($second)]);
        self::assertSame($first, $limiter->consume(new Request()));
        self::assertSame(['reset', 'accepted', 'accepted'], $first->calls);
    }

    public function testFailureStopsBeforeLaterSourcesAndDoesNotPoisonNextCall(): void
    {
        $failure = new LogicException('failed consume');
        $broken = new class($failure) {
            public int $calls = 0;

            public function __construct(private Throwable $failure)
            {
            }

            public function consume(int $tokens): never
            {
                ++$this->calls;
                throw $this->failure;
            }
        };
        $next = clone $broken;
        $first = $this->limit(false, 0, 8);
        $limiter = $this->chain([$this->source($first), $broken, $next]);
        try {
            $limiter->peek(new Request());
            self::fail('Expected the limiter to throw.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame(1, $broken->calls);
        self::assertSame(0, $next->calls);
        $limiter->sources = [$this->source($first)];
        self::assertSame($first, $limiter->consume(new Request()));
    }

    public function testLazyResultIsInitializedOnlyByTheFirstRead(): void
    {
        $events = [];
        $lazy = (new ReflectionClass(RateLimit::class))->newLazyGhost(static function (RateLimit $rate) use (&$events) {
            $events[] = 'init';
            $rate->__construct(1, new DateTimeImmutable('@2'), false, 1);
        });
        $limiter = $this->chain([$this->source($lazy), $this->source($this->limit(true, 0, 9))]);
        self::assertSame([], $events);
        self::assertSame($lazy, $limiter->peek(new Request()));
        self::assertSame(['init'], $events);
    }

    public function testMutableAndUninitializedResultProperties(): void
    {
        $first = $this->limit(true, 3, 1);
        $second = $this->limit(true, 2, 1);
        $limiter = $this->chain([$this->source($first), $this->source($second)]);
        $request = new Request();
        self::assertSame($second, $limiter->consume($request));
        (new ReflectionProperty(RateLimit::class, 'availableTokens'))->setValue($first, 1);
        self::assertSame($first, $limiter->peek($request));
        $missing = (new ReflectionClass(RateLimit::class))->newInstanceWithoutConstructor();
        $limiter->sources = [$this->source($first), $this->source($missing)];
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$accepted must not be accessed before initialization');
        $limiter->consume($request);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testResetHooksReceiveLiveValuesAfterEachComparison(): void
    {
        require __DIR__.'/Fixtures/RequestRateLimiterHooks.php';

        $first = $this->limit(true, 4, 1, 3);
        $second = $this->limit(false, 8, 2, 5);
        $chain = $this->chain([$this->source($first), $this->source($second)]);
        self::assertFalse(extension_loaded('symfony_rust') && symfony_rust_rate_limit_has_reset());
        $GLOBALS['rateCalls'] = [];
        self::assertSame($second, $chain->consume(new Request()));
        $expected = [[$first, 'getResetAt'], [null, $first->getResetAt()]];
        if (extension_loaded('symfony_rust')) {
            $expected[] = 'pick';
        }
        $expected[] = [$second, 'getResetAt'];
        $expected[] = [$first->getResetAt(), $second->getResetAt()];
        self::assertSame($expected, $GLOBALS['rateCalls']);
    }

    public function testLaterCallbackCanChangeTheCurrentWinner(): void
    {
        $first = $this->limit(true, 1, 3);
        $second = $this->limit(true, 2, 4);
        $third = $this->limit(true, 3, 5);
        $mutating = new class($first, $third) {
            public function __construct(private RateLimit $first, private RateLimit $third)
            {
            }

            public function consume(int $tokens): RateLimit
            {
                (new ReflectionProperty(RateLimit::class, 'availableTokens'))->setValue($this->first, 4);

                return $this->third;
            }
        };
        $chain = $this->chain([$this->source($first), $this->source($second), $mutating]);
        self::assertSame($third, $chain->consume(new Request()));
        self::assertSame(4, $first->getRemainingTokens());
    }

    public function testNativeFallbackLeavesVirtualAndLazyResultsAlone(): void
    {
        $ordinary = $this->limit(true, 1, 1);
        self::assertTrue(extension_loaded('symfony_rust') ? symfony_rust_rate_limit_has_reset() : method_exists($ordinary, 'getResetAt'));
        $subclass = new class(2, new DateTimeImmutable('@2'), true, 10) extends RateLimit {
            public function getRemainingTokens(): int
            {
                return 0;
            }
        };
        $lazy = (new ReflectionClass(RateLimit::class))->newLazyGhost(static function () {
            throw new LogicException('Unexpected initialization.');
        });
        $chain = $this->chain([$this->source($ordinary), $this->source($subclass)]);
        self::assertSame($subclass, $chain->consume(new Request()));
        if (extension_loaded('symfony_rust')) {
            self::assertSame([null, null, null], [
                symfony_rust_rate_limit_pick($ordinary, $subclass),
                symfony_rust_rate_limit_pick($subclass, $ordinary),
                symfony_rust_rate_limit_pick($ordinary, $lazy),
            ]);
        } else {
            self::assertFalse(function_exists('symfony_rust_rate_limit_pick'));
        }
        self::assertTrue((new ReflectionClass(RateLimit::class))->isUninitializedLazyObject($lazy));
    }

    private function limit(bool $accepted, int $remaining, int $retry, ?int $reset = null): RateLimit
    {
        return new RateLimit($remaining, new DateTimeImmutable('@'.$retry), $accepted, 29, null === $reset ? null : new DateTimeImmutable('@'.$reset));
    }

    private function source(RateLimit $limit): object
    {
        return new class($limit) {
            public function __construct(private RateLimit $limit)
            {
            }

            public function consume(int $tokens): RateLimit
            {
                return $this->limit;
            }
        };
    }

    private function chain(array $sources): AbstractRequestRateLimiter
    {
        return new class($sources) extends AbstractRequestRateLimiter {
            public function __construct(public array $sources)
            {
            }

            protected function getLimiters(Request $request): array
            {
                return $this->sources;
            }
        };
    }
}
