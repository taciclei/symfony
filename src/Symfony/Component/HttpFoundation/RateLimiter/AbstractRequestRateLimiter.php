<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RateLimiter;

use Symfony\Component\HttpFoundation\Internal\RequestLimiterReset;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * An implementation of PeekableRequestRateLimiterInterface that
 * fits most use-cases.
 *
 * @author Wouter de Jong <wouter@wouterj.nl>
 */
abstract class AbstractRequestRateLimiter implements PeekableRequestRateLimiterInterface
{
    use RequestLimiterReset;

    public function consume(Request $request): RateLimit
    {
        return $this->doConsume($request, 1);
    }

    public function peek(Request $request): RateLimit
    {
        return $this->doConsume($request, 0);
    }

    private function doConsume(Request $request, int $tokens): RateLimit
    {
        $limiters = $this->getLimiters($request);
        if (!$limiters) {
            $limiters = [new NoLimiter()];
        }

        static $supportsReset;
        $native = \extension_loaded('symfony_rust');
        $minimalRateLimit = null;
        $resetAt = null;
        foreach ($limiters as $limiter) {
            $rateLimit = $limiter->consume($tokens);

            if (!$minimalRateLimit) {
                $minimalRateLimit = $rateLimit;
            } elseif ($native
                && \is_object($rateLimit)
                && RateLimit::class === $rateLimit::class
                && null !== $replace = symfony_rust_rate_limit_pick($minimalRateLimit, $rateLimit)
            ) {
                if ($replace) {
                    $minimalRateLimit = $rateLimit;
                }
            } else {
                $minimalRateLimit = self::getMinimalRateLimit($minimalRateLimit, $rateLimit);
            }

            // Older RateLimiter releases may provide getResetAt() only on subclasses.
            if ($native && null === $supportsReset && $rateLimit instanceof RateLimit) {
                $supportsReset = symfony_rust_rate_limit_has_reset();
            }

            // The latest reset time is when all limiters are back to full capacity.
            if (($supportsReset && $rateLimit instanceof RateLimit) || method_exists($rateLimit, 'getResetAt')) {
                $resetAt = max($resetAt, $rateLimit->getResetAt());
            }
        }

        if (null === $resetAt || $resetAt == $minimalRateLimit->getResetAt()) {
            return $minimalRateLimit;
        }

        return new RateLimit($minimalRateLimit->getRemainingTokens(), $minimalRateLimit->getRetryAfter(), $minimalRateLimit->isAccepted(), $minimalRateLimit->getLimit(), $resetAt);
    }

    // Zend delegates unusual callbacks here so PHP retains visibility,
    // magic dispatch and the original argument diagnostics.
    private static function resetSourceScoped(mixed $limiter): void
    {
        $limiter->reset();
    }

    /**
     * @return LimiterInterface[] a set of limiters using keys extracted from the request
     */
    abstract protected function getLimiters(Request $request): array;

    private static function getMinimalRateLimit(RateLimit $first, RateLimit $second): RateLimit
    {
        if ($first->isAccepted() !== $second->isAccepted()) {
            return $first->isAccepted() ? $second : $first;
        }

        $firstRemainingTokens = $first->getRemainingTokens();
        $secondRemainingTokens = $second->getRemainingTokens();

        if ($firstRemainingTokens === $secondRemainingTokens) {
            return $first->getRetryAfter() < $second->getRetryAfter() ? $second : $first;
        }

        return $firstRemainingTokens > $secondRemainingTokens ? $second : $first;
    }
}
