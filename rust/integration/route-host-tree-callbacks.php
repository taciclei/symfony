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
use Symfony\Component\Routing\RouteCollection;

use function min as minimum;
use function restore_error_handler as restoreHandler;
use function set_error_handler as setHandler;
use function substr as slice;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_hostless')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
foreach (['/news', '/post/{id}', '/fr/blog', '/profile', '/'] as $i => $path) {
    $routes->add('route_'.$i, new Route($path));
}
$dumper = new CompiledUrlMatcherDumper($routes);
if ('late' === $phase) {
    $dumper->getCompiledRoutes();
} elseif ('literal' === $phase) {
    (new StaticPrefixCollection())->addRoute('/news', ['route_0']);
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
}

$first = $dumper->getCompiledRoutes();
$routes->get('route_4')->setHost('blog.test');
$mixed = $dumper->getCompiledRoutes();
$routes->get('route_4')->setHost('');
if ($first[0] || !$mixed[0] || $first !== $dumper->getCompiledRoutes()) {
    throw new \LogicException('Unexpected host tree.');
}

if ('builtin' === $phase && 'rust' === $mode) {
    $ordinary = new Route('/home');
    $custom = new class('/') extends Route {};
    $uninitialized = new Route('/');
    $clear = \Closure::bind(static function (Route $route) {
        unset($route->host);
    }, null, Route::class);
    $clear($uninitialized);
    $lazy = (new \ReflectionClass(Route::class))->newLazyGhost(static function () {
        throw new \LogicException('Unexpected lazy initialization.');
    });
    $ref = '';
    $referenced = new Route('/');
    $bind = \Closure::bind(static function (Route $route, &$host) {
        $route->host = &$host;
    }, null, Route::class);
    $bind($referenced, $ref);
    if (!symfony_rust_route_hostless($routes->all())
        || !symfony_rust_route_hostless([2 => $ordinary, 'other' => new Route('/next')])
        || symfony_rust_route_hostless(null)
        || symfony_rust_route_hostless([$ordinary, null])
        || symfony_rust_route_hostless([$ordinary, &$ordinary])
        || symfony_rust_route_hostless([$ordinary, new Route('/site', host: 'site.test')])
        || symfony_rust_route_hostless([$ordinary, $uninitialized])
        || symfony_rust_route_hostless([$ordinary, $lazy])
        || symfony_rust_route_hostless([$ordinary, $referenced])
        || symfony_rust_route_hostless([$ordinary, $custom])) {
        throw new \LogicException('Unexpected host grouping decision.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
