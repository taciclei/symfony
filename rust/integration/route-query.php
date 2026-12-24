<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Generator;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_udiff_assoc as compareQuery;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_filter_query')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('entry', new Route('/news'));
$routes->add('page', new Route('/news/{id}', ['mode' => 'full', 'size' => 10]));
$regular = new UrlGenerator($routes, new RequestContext());
$compiled = new CompiledUrlGenerator((new Dumper\CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), new RequestContext());
if ('exact' === $phase) {
    $regular->generate('page', ['id' => 4]);
}
if ('explicit' === $phase) {
    $regular->generate('entry', ['_query' => ['x' => 1]]);
}
if ('regular' === $phase) {
    $regular->generate('entry', ['q' => 'one']);
}
if ('compiled' === $phase) {
    $compiled->generate('page', ['id' => 7, 'size' => '10']);
}

$calls = [];
if ('builtin' !== $phase) {
    function array_udiff_assoc(array $input, array $defaults, callable $compare): array
    {
        $GLOBALS['calls'][] = [$input, $defaults];

        return compareQuery($input, $defaults, $compare) + ['via' => 'custom'];
    }
}

$urls = [];
$expected = [];
$bound = \in_array($phase, ['regular', 'compiled', 'builtin'], true);
for ($i = 0; $i < 3; ++$i) {
    foreach ([$regular, $compiled] as $generator) {
        $urls[] = $generator->generate('entry', ['q' => 'a b']);
        $urls[] = $generator->generate('page', ['id' => 1, 'size' => '10']);
        $urls[] = $generator->generate('page', ['id' => 2, 'extra' => 'x']);
        $expected[] = $bound ? '/news?q=a%20b' : '/news?q=a%20b&via=custom';
        $expected[] = $bound ? '/news/1' : '/news/1?via=custom';
        $expected[] = $bound ? '/news/2?extra=x' : '/news/2?extra=x&via=custom';
    }
}
if ($urls !== $expected || ($bound ? 0 : 18) !== \count($calls)) {
    throw new \LogicException('Unexpected default comparison.');
}

if ('builtin' === $phase && 'rust' === $mode) {
    // OPcache can share these literals across calls. Copies with a key
    // removed must be released even when the remaining value needs PHP.
    $run = static function (): void {
        if (['q' => 'news'] !== symfony_rust_route_filter_query(['page' => '01', 'q' => 'news'], ['page' => 1])
            || [1 => 'b'] !== symfony_rust_route_filter_query(['a', 'b'], ['a'])
            || null !== symfony_rust_route_filter_query([1, 2], [1, new \stdClass()])) {
            throw new \LogicException('Unexpected native query filtering.');
        }
    };
    for ($i = 0; $i < 128; ++$i) {
        $run();
    }
    $before = memory_get_usage();
    for ($i = 0; $i < 8192; ++$i) {
        $run();
    }
    if (memory_get_usage() - $before > 524288) {
        throw new \LogicException('Filtered queries retained memory.');
    }
}

echo json_encode([$calls, $urls], \JSON_THROW_ON_ERROR);
