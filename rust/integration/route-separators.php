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
use function preg_quote as quotePattern;
use function preg_replace as replacePattern;
use function str_contains as containsString;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_default_pattern')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = [
    'last' => new Route('/news/{id}'),
    'adjacent' => new Route('/news/{id}{page}'),
    'literal' => new Route('/news/{id}abc'),
    'same' => new Route('/news/{id}/part'),
    'different' => new Route('/news/{id}.{format}', ['format' => 'html']),
    'host' => new Route('/news', [], [], [], '{region}-{lang}.example.org'),
];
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

    function preg_quote($str, $delimiter = null)
    {
        $GLOBALS['calls'][] = ['quote', $str, $delimiter];

        return quotePattern($str, $delimiter);
    }

    function preg_replace($pattern, $replacement, $subject, $limit = -1, &$count = null)
    {
        $GLOBALS['calls'][] = ['replace', $pattern, $replacement, $subject];

        return replacePattern($pattern, $replacement, $subject, $limit, $count);
    }

    function str_contains($haystack, $needle)
    {
        $GLOBALS['calls'][] = ['contains', $haystack, $needle];

        return containsString($haystack, $needle);
    }
}

for ($i = 0; $i < 3; ++$i) {
    foreach ($routes as $route) {
        $compiled = RouteCompiler::compile($route);
        $calls[] = [$compiled->getRegex(), $compiled->getHostRegex()];
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    if (1 !== symfony_rust_route_default_pattern('', false, true, 0)
        || 3 !== symfony_rust_route_default_pattern('{id}', false, true, 0)
        || 11 !== symfony_rust_route_default_pattern('abc', true, false, 0)
        || 15 !== symfony_rust_route_default_pattern('abc', true, 1, 0)
        || 47 !== symfony_rust_route_default_pattern('/', false, true, 0)
        || 63 !== symfony_rust_route_default_pattern('.', false, true, 47)
        || '[^/]++' !== symfony_rust_route_default_pattern('', false, true, 1)
        || '[^\.]++' !== symfony_rust_route_default_pattern('', true, false, 1)
        || '[^/\-]+' !== symfony_rust_route_default_pattern('{a}-{b}', false, true, 63)
        || 63 !== symfony_rust_route_default_pattern("\n", false, true, 63)
        || 63 !== symfony_rust_route_default_pattern("\xff", true, true, 63)
        || -1 !== symfony_rust_route_default_pattern([], true, true, 0)
        || -1 !== symfony_rust_route_default_pattern('', null, true, 0)
        || -1 !== symfony_rust_route_default_pattern('', true, true, 64)) {
        throw new \LogicException('Unexpected default route pattern or function binding.');
    }

    $limit = ini_set('pcre.backtrack_limit', '37');
    try {
        if (63 !== symfony_rust_route_default_pattern('.html', false, true, 63)) {
            throw new \LogicException('The custom PCRE limit was ignored.');
        }
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
    matchPattern('//u', "\xff");
    if (63 !== symfony_rust_route_default_pattern('', false, true, 63) || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
        throw new \LogicException('The previous PCRE error was lost.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
