<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\Routing\\';
        if (str_starts_with($class, $prefix)) {
            require $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        }
    }, true, true);
}

foreach ([RouteCollection::class, Route::class, UrlMatcher::class, TraceableUrlMatcher::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
foreach ([1, 8, 64, 256, 1024] as $size) {
    $routes = new RouteCollection();
    for ($i = 0; $i < $size; ++$i) {
        $routes->add('route_'.$i, new Route('/catalogue/'.$i.'/{id}'));
    }
    $routes->add('target', new Route('/news/{id}'));
    $matcher = new UrlMatcher($routes, new RequestContext());
    $debug = new TraceableUrlMatcher($routes, new RequestContext());
    $count = max(1, intdiv($iterations, max(1, intdiv($size, 4))));
    $path = '/news/19';
    $expected = $matcher->match($path);
    if (['target', '19'] !== [$expected['_route'], $expected['id']]) {
        throw new LogicException('Unexpected matched route.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $matcher->match($path);
    }
    $timings['prefix match '.$size] = (hrtime(true) - $start) / $count;
    if ($expected !== $actual) {
        throw new LogicException('Unexpected final match.');
    }

    $traces = $debug->getTraces($path);
    if ($size + 1 !== count($traces) || TraceableUrlMatcher::ROUTE_MATCHES !== $traces[$size]['level']) {
        throw new LogicException('Unexpected candidate traces.');
    }
    $count = max(1, intdiv($count, 2));
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $debug->getTraces($path);
    }
    $timings['prefix trace '.$size] = (hrtime(true) - $start) / $count;
    if ($actual !== $traces) {
        throw new LogicException('Unexpected final candidate traces.');
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
