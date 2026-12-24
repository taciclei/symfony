<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['jit']['on'] ?? false)) {
    throw new LogicException('Unexpected cache directive runtime.');
}

function readDirectives(HeaderBag $bag): array
{
    return [$bag->hasCacheControlDirective('key'), $bag->getCacheControlDirective('key'), $bag->getCacheControlDirective('key')];
}

function withRawHooks(): HeaderBag
{
    return new class extends HeaderBag {
        public int $reads = 0;
        protected array $cacheControl {
            get => match (++$this->reads) {
                1 => ['key' => null],
                2 => ['key' => 'raw'],
                default => [],
            };
        }

        public function __construct()
        {
        }
    };
}

function withComputedHooks(): ResponseHeaderBag
{
    return new class extends ResponseHeaderBag {
        public int $reads = 0;
        protected array $computedCacheControl {
            get => match (++$this->reads) {
                1 => ['key' => null],
                2 => ['key' => 'computed'],
                default => [],
            };
        }

        public function __construct()
        {
        }
    };
}

$raw = 'raw' === $argv[2];
$ordinary = $raw ? new HeaderBag() : new ResponseHeaderBag();
for ($i = 0; $i < 8192; ++$i) {
    if ([false, null, null] !== readDirectives($ordinary)) {
        throw new LogicException('Unexpected directive during warmup.');
    }
}

for ($i = 0; $i < 8192; ++$i) {
    $bag = $raw ? withRawHooks() : withComputedHooks();
    if ([true, $argv[2], null] !== readDirectives($bag) || 3 !== $bag->reads) {
        throw new LogicException('A cache directive must read its property exactly once.');
    }
    if (0 === ($i & 7) && [false, null, null] !== readDirectives($ordinary)) {
        throw new LogicException('Unexpected directive after switching receivers.');
    }
}

echo "Cache directive reads passed 8192 iterations.\n";
