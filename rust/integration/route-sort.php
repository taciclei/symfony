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

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_order')
    || ('preload' === $loading) !== class_exists(RouteCollection::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('low', new Route('/low'));
if ('early' !== $phase) {
    if ('late' === $phase) {
        $routes->add('high', new Route('/high'), 7);
    }
    $routes->all();
}

// Declaring the function conditionally keeps it unbound until this point.
$calls = 0;
if (\in_array($phase, ['early', 'deferred', 'late'], true)) {
    function uksort(array &$routes, callable $compare): bool
    {
        ++$GLOBALS['calls'];
        if ($compare('low', 'high') <= 0) {
            throw new \LogicException('The priority comparison was lost.');
        }

        return krsort($routes);
    }
}

$routes->add('high', new Route('/high'), 7);
$keys = array_keys($routes->all());
$expected = 'late' === $phase ? ['high', 'low'] : ['low', 'high'];
if ($expected !== $keys || ('late' === $phase ? 0 : 1) !== $calls) {
    throw new \LogicException('Unexpected binding for '.$phase.' with '.$calls.' calls.');
}

// Force PHP comparison after a native read and keep the first binding.
(new \ReflectionProperty(RouteCollection::class, 'priorities'))->setValue($routes, ['high' => 1.5]);
if ($expected !== array_keys($routes->all()) || ('late' === $phase ? 0 : 2) !== $calls) {
    throw new \LogicException('The fallback changed the original sort binding.');
}
