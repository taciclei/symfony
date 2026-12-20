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

use function preg_match as matchPattern;
use function substr_replace as replaceBytes;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_capture_groups')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$cases = [
    'plain' => ['(one)', '(?:one)'],
    'special' => ['(?=two)two', '(?=two)two'],
    'named' => ['(?P<n>three)', '(?:three)'],
    'mixed' => ['(a)(?<b>c)', '(?:a)(?:c)'],
];
foreach ($cases as $key => [$rule, $expected]) {
    $routes[$key] = new Route('/news/{id}', [], ['id' => $rule]);
}
if (isset($routes[$phase])) {
    RouteCompiler::compile($routes[$phase]);
}

$calls = [];
if ('builtin' !== $phase) {
    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0)
    {
        $GLOBALS['calls'][] = ['match', $pattern, $subject, $flags, $offset];

        return matchPattern($pattern, $subject, $matches, $flags, $offset);
    }

    function substr_replace($string, $replacement, $offset, $length)
    {
        $GLOBALS['calls'][] = ['replace', $string, $replacement, $offset, $length];

        return replaceBytes($string, $replacement, $offset, $length);
    }
}

for ($i = 0; $i < 3; ++$i) {
    foreach ($routes as $key => $route) {
        $compiled = RouteCompiler::compile($route);
        if ([$cases[$key][1]] !== array_column($compiled->getTokens(), 2)) {
            throw new \LogicException('A compiled route requirement changed.');
        }
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    if (2 !== symfony_rust_route_capture_groups('(x)', 0)
        || 1 !== symfony_rust_route_capture_groups('(?:x)', 0)
        || 5 !== symfony_rust_route_capture_groups('(?<n>x)', 0)
        || 7 !== symfony_rust_route_capture_groups('(?<n>x)', 2)
        || '(?:x)(?:y)' !== symfony_rust_route_capture_groups('(?<n>x)(y)', 7)
        || -1 !== symfony_rust_route_capture_groups([], 0)
        || -1 !== symfony_rust_route_capture_groups('(x)', 8)) {
        throw new \LogicException('Unexpected capture group conversion.');
    }

    $limit = ini_set('pcre.backtrack_limit', '37');
    try {
        if (7 !== symfony_rust_route_capture_groups('(?<n>x)', 7)) {
            throw new \LogicException('The custom PCRE limit was ignored.');
        }
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
    matchPattern('//u', "\xff");
    if (7 !== symfony_rust_route_capture_groups('(?<n>x)', 7) || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
        throw new \LogicException('The previous PCRE error was lost.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
