<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use function str_starts_with as startsWith;
use function strpos as positionOf;
use function strrchr as fromLastOccurrence;
use function substr as sliceString;
use function trim as trimString;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== \extension_loaded('symfony_rust') || !class_exists(Request::class)) {
    throw new \LogicException('Unexpected request backend.');
}

$read = Request::getStructuredSuffixFormat(...);
// Let this PHP build decide if OPcache shares the two substr bindings.
// The two argument counts can have different call caches.
function suffixKey(?string $value): ?string
{
    if (!$value) {
        return null;
    }
    if (false !== $pos = strpos($value, ';')) {
        $value = trim(substr($value, 0, $pos));
    }
    if (!str_starts_with($value, 'application/') || false === $suffix = strrchr($value, '+')) {
        return null;
    }

    return substr($suffix, 1);
}

$initial = match ($argv[2]) {
    'early' => null,
    'plain' => 'text/plain',
    'suffix' => 'application/a+json',
    'parameters' => 'application/json; q=1',
    'all' => 'application/a+json; q=1',
    default => throw new \LogicException('Unexpected phase.'),
};
suffixKey($initial);
$read($initial);
$log = [];
if (true) {
    function strpos(string $value, string $needle): int|false
    {
        $GLOBALS['log'][] = 'position';

        return positionOf($value, $needle);
    }

    function trim(string $value): string
    {
        $GLOBALS['log'][] = 'trim';

        return trimString($value);
    }

    function substr(string $value, int $offset, ?int $length = null): string
    {
        $GLOBALS['log'][] = null === $length ? 'key' : 'parameters';

        return sliceString($value, $offset, $length);
    }

    function str_starts_with(string $value, string $prefix): bool
    {
        $GLOBALS['log'][] = 'prefix';

        return startsWith($value, $prefix);
    }

    function strrchr(string $value, string $needle): string|false
    {
        $GLOBALS['log'][] = 'last';

        return fromLastOccurrence($value, $needle);
    }
}
$field = 'application/a+b+xml; charset=utf-8';
if ('xml' !== suffixKey($field)) {
    throw new \LogicException('Unexpected reference suffix.');
}
$expected = $log;
for ($i = 0; $i < 4096; ++$i) {
    $log = [];
    if ('xml' !== $read($field) || $expected !== $log) {
        throw new \LogicException('Unexpected suffix calls '.implode(', ', $log));
    }
}

echo "Request suffix passed 4096 iterations.\n";
