<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher\Dumper;

use Symfony\Component\Routing\Route;

use function min as minimum;
use function preg_match as matchPattern;
use function restore_error_handler as restoreHandler;
use function set_error_handler as setHandler;
use function substr as slice;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_common_prefix')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$pairs = [
    'literal' => ['/news', '/new'],
    'equal' => ['/news/(ab)', '/news/(ab)'],
    'group' => ['/news/([^/]++)a', '/news/([^/]++)b'],
    'utf8' => ['/café', '/cafè'],
    'fixed' => ['/news/(ab)a', '/news/(ab)b'],
    'variable' => ['/news/(a+)a', '/news/(a+)b'],
];
$tree = new StaticPrefixCollection();
$method = new \ReflectionMethod($tree, 'getCommonPrefix');
if (isset($pairs[$phase])) {
    $method->invoke($tree, ...$pairs[$phase]);
}

$calls = [];
if ('builtin' !== $phase) {
    function min(...$values)
    {
        $GLOBALS['calls'][] = ['minimum', $values];

        return minimum(...$values);
    }

    function set_error_handler($callback, $levels = \E_ALL)
    {
        $GLOBALS['calls'][] = ['set', $levels];

        return setHandler($callback, $levels);
    }

    function restore_error_handler()
    {
        $GLOBALS['calls'][] = ['restore'];

        return restoreHandler();
    }

    function substr($string, $offset, $length = null)
    {
        $GLOBALS['calls'][] = ['slice', $string, $offset, $length];

        return slice($string, $offset, $length);
    }

    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0)
    {
        $GLOBALS['calls'][] = ['match', $pattern, $subject];

        return matchPattern($pattern, $subject, $matches, $flags, $offset);
    }
}

for ($i = 0; $i < 3; ++$i) {
    foreach ($pairs as $pair) {
        $calls[] = [$method->invoke($tree, ...$pair), preg_last_error()];
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    matchPattern('//', '');
    if (1 !== symfony_rust_route_common_prefix('/news', '/new', 1, 0)
        || 3 !== symfony_rust_route_common_prefix('/(ab)', '/(ab)', 1, 0)
        || 7 !== symfony_rust_route_common_prefix('/([a]++)x', '/([a]++)y', 1, 0)
        || 9 !== symfony_rust_route_common_prefix('/café', '/cafè', 1, 0)
        || ['/caf', '/caf'] !== symfony_rust_route_common_prefix('/café', '/cafè', 1, 15)
        || ['/([a]++)', '/'] !== symfony_rust_route_common_prefix('/([a]++)x', '/([a]++)y', 1, 15)
        || 15 !== symfony_rust_route_common_prefix('/(a+)x', '/(a+)y', 1, 15)
        || 15 !== symfony_rust_route_common_prefix("/a\x80", "/a\x81", 1, 15)
        || -1 !== symfony_rust_route_common_prefix([], '/', 0, 0)
        || -1 !== symfony_rust_route_common_prefix('/', '/', -1, 0)
        || -1 !== symfony_rust_route_common_prefix('/', '/', 0, 16)) {
        throw new \LogicException('Unexpected grouping result or binding.');
    }

    matchPattern('//u', "\xff");
    if (['/new', '/new'] !== symfony_rust_route_common_prefix('/news', '/new', 1, 15)
        || 15 !== symfony_rust_route_common_prefix('/café', '/cafè', 1, 15)
        || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
        throw new \LogicException('Unexpected error state.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
