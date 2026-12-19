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

use function max as latest;
use function method_exists as hasMethod;
use function symfony_rust_rate_limit_pick as pickLimit;

function method_exists(object|string $object, string $method): bool
{
    $GLOBALS['rateCalls'][] = [$object, $method];

    return hasMethod($object, $method);
}

function max(mixed $first, mixed $second): mixed
{
    $GLOBALS['rateCalls'][] = [$first, $second];

    return latest($first, $second);
}

function symfony_rust_rate_limit_pick(mixed $current, mixed $candidate): ?bool
{
    $GLOBALS['rateCalls'][] = 'pick';

    return pickLimit($current, $candidate);
}
