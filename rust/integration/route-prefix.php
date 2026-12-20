<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function rtrim as trimBytes;
use function str_starts_with as startsWith;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_prefix')
    || ('preload' === $loading) !== class_exists(UrlMatcher::class, false)
    || ('preload' === $loading) !== class_exists(TraceableUrlMatcher::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('root', new Route('/'));
$routes->add('item', new Route('/item'));
$routes->add('fallback', new Route('/{name}'));
$normal = new UrlMatcher($routes, new RequestContext());
$trace = new TraceableUrlMatcher($routes, new RequestContext());

// The root only binds rtrim. Each matcher binds str_starts_with separately.
if ('empty' === $phase) {
    $normal->match('/');
    $trace->getTraces('/');
}
if ('normal' === $phase || 'full' === $phase) {
    $normal->match('/item');
}
if ('trace' === $phase || 'full' === $phase) {
    $trace->getTraces('/item');
}

$calls = [];
if ('starts' !== $phase) {
    function rtrim(string $value, string $characters): string
    {
        $GLOBALS['calls'][] = ['trim', $value, $characters];

        return trimBytes($value, $characters);
    }
}
if ('trim' !== $phase) {
    function str_starts_with(string $path, string $prefix): bool
    {
        $GLOBALS['calls'][] = ['starts', $path, $prefix];

        return '/item' !== $prefix && startsWith($path, $prefix);
    }
}

$selected = [];
foreach ([$normal, $trace] as $matcher) {
    for ($i = 0; $i < 2; ++$i) {
        $selected[] = $matcher->match('/item')['_route'];
    }
}
$expected = match ($phase) {
    'early', 'empty', 'starts' => ['fallback', 'fallback', 'fallback', 'fallback'],
    'normal' => ['item', 'item', 'fallback', 'fallback'],
    'trace' => ['fallback', 'fallback', 'item', 'item'],
    'trim', 'full' => ['item', 'item', 'item', 'item'],
};
if ($selected !== $expected) {
    throw new \LogicException('A prefix check ignored the resolved function.');
}

echo json_encode([$calls, $selected], \JSON_THROW_ON_ERROR);
