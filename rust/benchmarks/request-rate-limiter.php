<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\Reservation;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([AbstractRequestRateLimiter::class, Request::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

final class FixedResultLimiter implements LimiterInterface
{
    public function __construct(private RateLimit $response)
    {
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        throw new LogicException('Unexpected reservation.');
    }

    public function consume(int $tokens = 1): RateLimit
    {
        return $this->response;
    }

    public function reset(): void
    {
    }
}

final class MeasuredRequestLimiter extends AbstractRequestRateLimiter
{
    public function __construct(private array $limiters)
    {
    }

    protected function getLimiters(Request $request): array
    {
        return $this->limiters;
    }
}

final class ForwardingRateLimit extends RateLimit
{
    public function isAccepted(): bool
    {
        return parent::isAccepted();
    }

    public function getResetAt(): ?DateTimeImmutable
    {
        return parent::getResetAt();
    }
}

$request = new Request();
$empty = new MeasuredRequestLimiter([]);
$cases = ['limit empty' => [static fn () => $empty->consume($request)->getRemainingTokens(), \PHP_INT_MAX]];
foreach ([1, 2, 4, 16, 64] as $width) {
    foreach (['ordinary', 'override', 'timestamps', 'blocked', 'tie'] as $label) {
        $limiters = [];
        $class = 'override' === $label ? ForwardingRateLimit::class : RateLimit::class;
        for ($i = 0; $i < $width; ++$i) {
            $result = new $class(
                'tie' === $label ? 2 : $width - $i,
                new DateTimeImmutable('@'.(100 + $i)),
                'blocked' !== $label || 0 !== $i,
                100,
                'timestamps' === $label ? new DateTimeImmutable('@'.(200 - $i)) : null,
            );
            $limiters[] = new FixedResultLimiter($result);
        }

        $limiter = new MeasuredRequestLimiter($limiters);
        $expected = match ($label) {
            'blocked' => $width,
            'tie' => 2,
            default => 1,
        };
        $cases['limit '.$label.' '.$width] = [static fn () => $limiter->consume($request)->getRemainingTokens(), $expected];
        if ('ordinary' === $label) {
            $cases['limit peek '.$width] = [static fn () => $limiter->peek($request)->getRemainingTokens(), 1];
            // Reset has no selection policy. Its PHP loop serves as a control.
            $cases['limit reset '.$width] = [static fn () => $limiter->reset($request), null];
        }

        $selected = $limiter->peek($request);
        if ($selected->isAccepted() !== ('blocked' !== $label)
            || $selected->getRetryAfter()->getTimestamp() !== ('blocked' === $label ? 100 : 99 + $width)
            || $selected->getResetAt()?->getTimestamp() !== ('timestamps' === $label ? 200 : null)
        ) {
            throw new LogicException('Unexpected decision for '.$label.' with '.$width.' limiters.');
        }
    }
}

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
