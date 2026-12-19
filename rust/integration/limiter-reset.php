<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Internal\RequestLimiterReset;
use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$method = new ReflectionMethod(AbstractRequestRateLimiter::class, 'reset');
if ($native !== extension_loaded('symfony_rust') || ($native && !ini_get('opcache.preload')) !== $method->isInternal()) {
    throw new LogicException('Unexpected limiter reset implementation.');
}
require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/RequestLimiterReset.php';
if ($method->isInternal() !== (new ReflectionClass(RequestLimiterReset::class))->isInternal()) {
    throw new LogicException('The reset trait changed on a repeated include.');
}

// No unvisited source may remain reachable through an exception trace.
ini_set('zend.exception_ignore_args', '0');
$throwing = new class extends AbstractRequestRateLimiter {
    public WeakReference $tail;

    protected function getLimiters(Request $request): array
    {
        $tail = new stdClass();
        $this->tail = WeakReference::create($tail);

        return [new class {
            public function reset(): void
            {
                throw new LogicException('Stop here.');
            }
        }, $tail];
    }
};
try {
    $throwing->reset(new Request());
    throw new RuntimeException('An exception was lost during limiter reset.');
} catch (LogicException $error) {
    if ('Stop here.' !== $error->getMessage() || null !== $throwing->tail->get()) {
        throw new RuntimeException('An unvisited limiter survived the snapshot.', previous: $error);
    }
}

$chain = new class extends AbstractRequestRateLimiter {
    public array $sources;
    public int $reads = 0;

    protected function getLimiters(Request $request): array
    {
        ++$this->reads;

        return $this->sources;
    }
};
$first = new class {
    public int $calls = 0;

    public function reset(): void
    {
        ++$this->calls;
    }
};
$second = new class {
    public int $calls = 0;

    public function reset(int $amount = 1): void
    {
        $this->calls += $amount;
    }
};
$request = new Request();
$next = $first;
for ($i = 1; $i <= 4096; ++$i) {
    $next = $i % 2 ? $first : $second;
    $chain->sources = match ($i % 4) {
        0 => [$first, $second, $first, $second],
        1 => ['one' => $first, 7 => $second, 'last' => &$next, 3 => $second],
        2 => [0 => $first, 2 => $first, 4 => $second, 6 => &$next],
        3 => [$second, $second, $first, $first],
    };
    $chain->reset(request: $request);
    if ($i !== $chain->reads || 2 * $i !== $first->calls || 2 * $i !== $second->calls) {
        throw new LogicException('Unexpected callback count after limiter reset.');
    }
}

echo "Limiter resets passed 4096 iterations.\n";
