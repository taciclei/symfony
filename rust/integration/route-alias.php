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

use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;

use function array_search as nativeSearch;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_alias')
    || ('preload' === $loading) !== class_exists(RouteCollection::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('target', new Route('/a'));
$routes->addAlias('start', 'middle');
$routes->addAlias('middle', 'target');
$dumper = new CompiledUrlGeneratorDumper($routes);
if ('early' !== $phase) {
    $routes->get('target');
    $routes->get('missing');
}
if ('lookup' === $phase || 'full' === $phase) {
    $routes->get('start');
}
if ('compile' === $phase || 'full' === $phase) {
    $dumper->getCompiledAliases();
}

$calls = [];
if (isset($phase)) {
    function array_search(string $needle, array $visited, bool $strict): int|false
    {
        $GLOBALS['calls'][] = ['lookup', $needle, $visited, $strict];

        return nativeSearch($needle, $visited, $strict);
    }
}

namespace Symfony\Component\Routing\Generator\Dumper;

use function array_search as nativeSearch;

if (isset($phase)) {
    function array_search(string $needle, array $visited, bool $strict): int|false
    {
        $GLOBALS['calls'][] = ['compile', $needle, $visited, $strict];

        return nativeSearch($needle, $visited, $strict);
    }
}

$rows = [$routes->get('start')->getPath(), $dumper->getCompiledAliases()];
$expected = match ($phase) {
    'early', 'direct' => ['lookup', 'lookup', 'compile'],
    'lookup' => ['compile'],
    'compile' => ['lookup', 'lookup'],
    'full' => [],
};
if ($expected !== array_column($calls, 0)) {
    throw new \LogicException('Unexpected array_search bindings.');
}

echo json_encode([$calls, $rows], \JSON_THROW_ON_ERROR);
