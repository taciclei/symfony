<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Generator;

use function array_pop as popValue;
use function explode as splitValue;
use function implode as joinValues;
use function str_repeat as repeatValue;
use function strpos as findPosition;
use function substr as substring;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_relative')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$start = match ($phase) {
    'early' => null,
    'equal' => ['/same', '/same'],
    'unrooted' => ['one', 'two'],
    'source' => ['/a', 'b'],
    'target' => ['a', '/b'],
    'prefix' => ['/shop/1', '/shop/'],
    'plain' => ['/shop/1', '/shop/2'],
    'full' => ['/shop/1', '/shop/2:3'],
};
if ($start) {
    UrlGenerator::getRelativePath(...$start);
    UrlGenerator::getRelativePath(...$start);
}

$calls = [];
// These declarations take effect only after the initial calls.
if (isset($phase)) {
    function explode(string $separator, string $value): array
    {
        $GLOBALS['calls'][] = 'explode';

        return splitValue($separator, $value);
    }

    function substr(string $value, int $offset): string
    {
        $GLOBALS['calls'][] = 'substr';

        return substring($value, $offset);
    }

    function array_pop(array &$values): mixed
    {
        $GLOBALS['calls'][] = 'pop';

        return popValue($values);
    }

    function str_repeat(string $value, int $count): string
    {
        $GLOBALS['calls'][] = 'repeat';

        return repeatValue($value, $count);
    }

    function implode(string $separator, array $values): string
    {
        $GLOBALS['calls'][] = 'implode';

        return joinValues($separator, $values);
    }

    function strpos(string $value, string $needle): int|false
    {
        $GLOBALS['calls'][] = 'find '.$needle;

        return findPosition($value, $needle);
    }
}

if ('./b:c' !== UrlGenerator::getRelativePath('/shop/a', '/shop/b:c')) {
    throw new \LogicException('Relative URL changed after binding.');
}
if (\in_array($phase, ['early', 'equal'], true) && 10 !== \count($calls)) {
    throw new \LogicException('Expected ten unbound calls.');
}
if ('full' === $phase && $calls) {
    throw new \LogicException('Lost the first binding.');
}
echo json_encode($calls, \JSON_THROW_ON_ERROR);
