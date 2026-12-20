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
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_prefix_candidate')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$tree = new StaticPrefixCollection();
$initial = ['/A/alpha', '/B', '/C', '/D', '/E'];
if ('early' !== $phase) {
    foreach ($initial as $i => $path) {
        $tree->addRoute($path, [$i]);
    }
}
if ('group' === $phase) {
    $tree->addRoute('/A/([^/]++)/f', ['group']);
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

if ('early' === $phase) {
    foreach ($initial as $i => $path) {
        $tree->addRoute($path, [$i]);
    }
}

matchPattern('//u', "\xff");
foreach (['/Z', '/X', '/A/beta', '/M', '/(.*)', '/A/gamma', '/café', '/cafè'] as $i => $path) {
    $tree->addRoute($path, ['r'.$i]);
    $calls[] = [preg_last_error(), serialize($tree)];
}

if ('builtin' === $phase && 'rust' === $mode) {
    $items = array_fill(0, 5, []);
    if (0 !== symfony_rust_route_prefix_candidate('/A/a', '/A/a', '/', $initial, $initial, $items)
        || 2 !== symfony_rust_route_prefix_candidate('/C/c', '/C/c', '/', $initial, $initial, $items)
        || 4 !== symfony_rust_route_prefix_candidate('/E/e', '/E/e', '/', $initial, $initial, $items)
        || -1 !== symfony_rust_route_prefix_candidate('/X', '/X', '/', $initial, $initial, $items)
        || -1 !== symfony_rust_route_prefix_candidate('/(.*)', '/', '/', $initial, $initial, $items)
        || 4 !== symfony_rust_route_prefix_candidate("/\x80", "/\x80", '/', $initial, $initial, $items)) {
        throw new \LogicException('Unexpected sibling index.');
    }

    $holes = $initial;
    unset($holes[2]);
    $invalid = $initial;
    $invalid[4] = [];
    if (null !== symfony_rust_route_prefix_candidate('/A', '/A', '/', $initial, $initial, [])
        || null !== symfony_rust_route_prefix_candidate('/A', '/A', '/', $holes, $holes, $holes)
        || null !== symfony_rust_route_prefix_candidate('/A', '/A', '/', $invalid, $initial, $items)
        || null !== symfony_rust_route_prefix_candidate('A', 'A', '/', $initial, $initial, $items)
        || null !== symfony_rust_route_prefix_candidate([], '/', '/', $initial, $initial, $items)
        || null !== symfony_rust_route_prefix_candidate('/A', '/A', '/', $initial, null, $items)) {
        throw new \LogicException('Invalid list accepted.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
