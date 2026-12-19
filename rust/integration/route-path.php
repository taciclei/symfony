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

use function ltrim as trimLeading;
use function strpbrk as findMarker;
use function trim as trimEdges;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_path')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_host')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

if ('early' !== $phase) {
    $first = (new \ReflectionClass(Route::class))->newInstanceWithoutConstructor();
    if ('host' === $phase) {
        $first->setHost('example.test');
    } elseif ('path' === $phase) {
        $first->setPath('example');
    } else {
        $first->__construct('/a/{id?2}');
    }
}

$calls = [];
// Install namespace overrides only after the selected methods have run.
if (isset($phase)) {
    function strpbrk(string $value, string $characters): string|false
    {
        $GLOBALS['calls'][] = 'strpbrk';

        return findMarker($value, $characters);
    }

    function trim(string $value): string
    {
        $GLOBALS['calls'][] = 'trim';

        return trimEdges($value);
    }

    function ltrim(string $value, string $characters): string
    {
        $GLOBALS['calls'][] = 'ltrim';

        return trimLeading($value, $characters);
    }
}

$route = new Route('/b');
$rows = [$route->getPath()];
foreach (['//simple', '/x/{id?2}', "/x//a\0", '  /x/', '/x/1', '/{foo:bar}'] as $pattern) {
    $route->setPath($pattern);
    $route->setHost('user.example');
    $rows[] = [$route->getPath(), $route->getDefaults(), $route->getHost()];
}
if ('early' === $phase && 28 !== \count($calls)) {
    throw new \LogicException('Expected PHP calls for all paths and hosts.');
}
if ('full' === $phase && $calls) {
    throw new \LogicException('Lost the first binding.');
}

echo json_encode([$calls, $rows], \JSON_THROW_ON_ERROR);
