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
use function str_repeat as repeatText;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_expression')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = [
    'text' => new Route('/news.html'),
    'leading' => new Route('/{id}', ['id' => null]),
    'variable' => new Route('/{id}'),
    'optional' => new Route('/news/{id}', ['id' => null]),
    'host' => new Route('/news', [], [], [], '{region}-{lang}.example.org'),
    'nested' => new Route('/{year}/{month}', ['year' => '2026', 'month' => '01']),
];
if (isset($routes[$phase])) {
    RouteCompiler::compile($routes[$phase]);
}

$calls = [];
if ('builtin' !== $phase) {
    function preg_quote($str, $delimiter = null)
    {
        $GLOBALS['calls'][] = ['quote', $str, $delimiter];

        return quotePattern($str, $delimiter);
    }

    function str_repeat($string, $times)
    {
        $GLOBALS['calls'][] = ['repeat', $string, $times];

        return repeatText($string, $times);
    }
}

for ($i = 0; $i < 3; ++$i) {
    foreach ($routes as $route) {
        $compiled = RouteCompiler::compile($route);
        $calls[] = [$compiled->getRegex(), $compiled->getHostRegex()];
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    $text = ['text', '/news'];
    $variable = ['variable', '/', '.+', 'id'];
    $tokens = [$text, $variable];
    if (1 !== symfony_rust_route_expression([$text], \PHP_INT_MAX, false, 0)
        || 2 !== symfony_rust_route_expression([$variable], 0, false, 0)
        || 4 !== symfony_rust_route_expression([$variable], \PHP_INT_MAX, false, 0)
        || 13 !== symfony_rust_route_expression($tokens, 1, false, 0)
        || 14 !== symfony_rust_route_expression([$variable, $variable], 0, false, 0)
        || 15 !== symfony_rust_route_expression($tokens, 1, false, 2)
        || '{^/news(?:/(?P<id>.+))?$}sD' !== symfony_rust_route_expression($tokens, 1, false, 15)
        || '{^/news/(?P<id>.+)$}sDi' !== symfony_rust_route_expression($tokens, \PHP_INT_MAX, true, 15)
        || 15 !== symfony_rust_route_expression([['text', null]], 0, false, 15)
        || 15 !== symfony_rust_route_expression([2 => $text], 0, false, 15)
        || 15 !== symfony_rust_route_expression([['variable', '/']], 0, false, 15)
        || -1 !== symfony_rust_route_expression(null, 0, false, 0)
        || -1 !== symfony_rust_route_expression([], -1, false, 0)
        || -1 !== symfony_rust_route_expression([], 0, null, 0)
        || -1 !== symfony_rust_route_expression([], 0, false, 16)) {
        throw new \LogicException('Unexpected expression or function binding.');
    }

    $limit = ini_set('pcre.backtrack_limit', '37');
    try {
        if (15 !== symfony_rust_route_expression($tokens, 1, false, 15)) {
            throw new \LogicException('The custom PCRE limit was ignored.');
        }
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
    matchPattern('//u', "\xff");
    if (15 !== symfony_rust_route_expression($tokens, 1, false, 15) || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
        throw new \LogicException('The previous PCRE error was lost.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
