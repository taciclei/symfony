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
foreach ([
    'root' => ['/', '/'],
    'file' => ['/article', '/article'],
    'directory' => ['/article/', '/article/'],
    'item' => ['/article/{id}', '/article/15'],
    'end' => ['/article/{id}/', '/article/15/'],
    'extension' => ['/article/{id}.{ext}', '/article/15.html'],
    'prefix' => ['/news/{slug}', '/news/edition'],
    'many' => ['/news/{slug}', '/news/edition'],
    'wide' => ['/'.str_repeat('item/', 20).'{page}', '/'.str_repeat('item/', 20).'15'],
] as $name => [$pattern, $path]) {
    $routes = new RouteCollection();
    $size = match ($name) {
        'many' => 16,
        'prefix' => 4,
        default => 0,
    };
    for ($i = 0; $i < $size; ++$i) {
        $routes->add('other'.$i, new Route('/news/{id}', [], ['id' => '\d{'.($i + 1).'}']));
    }
    $routes->add('test', new Route($pattern));
    $matcher = new UrlMatcher($routes, new RequestContext());
    $debug = new TraceableUrlMatcher($routes, new RequestContext());
    $count = max(1, intdiv($iterations, 1 + $size));
    $expected = $matcher->match($path);
    if ('test' !== $expected['_route']) {
        throw new LogicException('Unexpected match for '.$name);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $matcher->match($path);
    }
    $timings['slash '.$name] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unexpected final match for '.$name);
    }

    $traces = $debug->getTraces($path);
    if (TraceableUrlMatcher::ROUTE_MATCHES !== $traces[array_key_last($traces)]['level']) {
        throw new LogicException('Unexpected trace for '.$name);
    }
    $count = max(1, intdiv($count, 2));
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $debug->getTraces($path);
    }
    $timings['trace '.$name] = (hrtime(true) - $start) / $count;
    if ($actual !== $traces) {
        throw new LogicException('Unexpected final trace for '.$name);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
