<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing;

use function str_ends_with as endsWith;
use function str_starts_with as startsWith;
use function strpos as position;
use function substr as substring;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_requirement')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$route = new Route('/a');
$initial = match ($phase) {
    'early' => [],
    'plain' => ['foo'],
    'caret' => ['^foo'],
    'dollar' => ['foo$'],
    'both' => ['^foo$'],
    'absolute' => ['\Afoo\z'],
    'inner' => ['foo\zbar\z'],
    'full' => ['^foo$', '\Afoo\z'],
};
foreach ($initial as $requirement) {
    $route->setRequirement('item', $requirement);
}

$calls = [];
if (isset($phase)) {
    function str_starts_with(string $value, string $prefix): bool
    {
        $GLOBALS['calls'][] = ['prefix', $value, $prefix];

        return startsWith($value, $prefix);
    }

    function str_ends_with(string $value, string $suffix): bool
    {
        $GLOBALS['calls'][] = ['suffix', $value, $suffix];

        return endsWith($value, $suffix);
    }

    function substr(string $value, int $offset, ?int $length = null): string
    {
        $GLOBALS['calls'][] = ['substr', $value, $offset, $length];

        return substring($value, $offset, $length);
    }

    function strpos(string $value, string $needle): int|false
    {
        $GLOBALS['calls'][] = ['position', $value, $needle];

        return position($value, $needle);
    }
}

$rows = [];
foreach (['foo', '^bar', 'x$', '\Az', 'a\z', '^b$', '\Ac\z', 'z\z\z', '0', 'x\zy', '^$', ''] as $pattern) {
    try {
        $route->setRequirement('item', $pattern);
        $rows[] = $route->getRequirement('item');
    } catch (\InvalidArgumentException $e) {
        $rows[] = $e->getMessage();
    }
}
if ('early' === $phase && !$calls) {
    throw new \LogicException('Expected PHP calls for unbound requirements.');
}
if ('full' === $phase && $calls) {
    throw new \LogicException('Lost the first bindings.');
}

echo json_encode([$calls, $rows], \JSON_THROW_ON_ERROR);
