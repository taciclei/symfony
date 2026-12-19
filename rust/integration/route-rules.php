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

use function array_map as mapValues;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_methods')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_schemes')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

if ('early' !== $phase) {
    $first = (new \ReflectionClass(Route::class))->newInstanceWithoutConstructor();
    if ('methods' === $phase) {
        $first->setMethods('get');
    } elseif ('schemes' === $phase) {
        $first->setSchemes('http');
    } else {
        $first->__construct('/');
    }
}

$calls = [];
if (isset($phase)) {
    function array_map(string $callback, array $values): array
    {
        $GLOBALS['calls'][] = [$callback, $values];

        return ['override' => $callback] + mapValues($callback, $values);
    }
}

$route = new Route('/a');
$rows = [[$route->getMethods(), $route->getSchemes()]];
foreach (['post', 'HTTP', ['a' => 'puT', 20 => 'hTtps'], [], [1, 'item']] as $input) {
    $route->setMethods($input);
    $route->setSchemes($input);
    $rows[] = [$route->getMethods(), $route->getSchemes()];
}
if ('early' === $phase && 12 !== \count($calls)) {
    throw new \LogicException('Expected PHP calls for both unbound methods.');
}
if ('full' === $phase && $calls) {
    throw new \LogicException('Lost the first bindings.');
}

echo json_encode([$calls, $rows], \JSON_THROW_ON_ERROR);
