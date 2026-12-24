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

use function preg_match as matchPattern;
use function str_starts_with as startsWith;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_static_conflict')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
for ($i = 0; $i < 16; ++$i) {
    $routes->add('variable_'.$i, new Route('/section_'.$i.'/{name}'));
}
$routes->add('number', new Route('/items/{id}', requirements: ['id' => '\d+']));
$routes->add('name', new Route('/items/{slug}'));
$routes->add('listing', new Route('/all'));
$routes->add('detail', new Route('/items/new'));
$dumper = new CompiledUrlMatcherDumper($routes);
$group = new \ReflectionMethod($dumper, 'groupStaticRoutes');
if ('late' === $phase) {
    $group->invoke($dumper, $routes);
} elseif ('empty' === $phase) {
    $routes->add('empty', new Route('/{path}/archive'), 1);
}

$calls = [];
if ('builtin' !== $phase) {
    function str_starts_with($url, $prefix)
    {
        $GLOBALS['calls'][] = ['prefix', $url, $prefix];

        return startsWith($url, $prefix);
    }

    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0)
    {
        $GLOBALS['calls'][] = ['regex', $pattern, $subject];

        return matchPattern($pattern, $subject, $matches, $flags, $offset);
    }
}

[$static, $dynamic] = $group->invoke($dumper, $routes);
if (!isset($static['/all']['listing']) || null === $dynamic->get('detail')) {
    throw new \LogicException('Unexpected static route grouping.');
}
if ('early' === $phase && !$calls) {
    throw new \LogicException('Missing namespace callbacks.');
}

if ('builtin' === $phase && 'rust' === $mode) {
    $groups = [[null, '', '/first'], [null, '', '/section'], [null, '', "/\0\xff"]];
    if (3 !== symfony_rust_route_static_conflict($groups, '/none')
        || 1 !== symfony_rust_route_static_conflict($groups, '/section/new')
        || 2 !== symfony_rust_route_static_conflict($groups, "/\0\xff/new")
        || 1 !== symfony_rust_route_static_conflict(null, null)
        || 1 !== symfony_rust_route_static_conflict([$groups[0], null], '/none')
        || 1 !== symfony_rust_route_static_conflict([$groups[0], [null, '', []]], '/none')
        || 1 !== symfony_rust_route_static_conflict([$groups[0], [null, '', '']], '/none')
        || 1 !== symfony_rust_route_static_conflict([1 => $groups[0], 3 => $groups[1]], '/none')) {
        throw new \LogicException('Unexpected route prefix index.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
