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
foreach ([1, 8, 32, 64, 'wide'] as $label) {
    $width = 'wide' === $label ? 8 : $label;
    $prefix = 'wide' === $label ? '/'.str_repeat('segment/', 70) : '/entry/';
    $matchers = $debuggers = $paths = $expected = $traces = [];
    for ($i = 0; $i < $width; ++$i) {
        $routes = new RouteCollection();
        $base = $prefix.$i.'/';
        $suffix = $i % 2 ? '/' : '';
        $routes->add('entry'.$i, new Route($base.'{id}'.$suffix));
        $paths[] = $path = $base.'19'.$suffix;
        $matchers[] = $matcher = new UrlMatcher($routes, new RequestContext());
        $debuggers[] = $debug = new TraceableUrlMatcher($routes, new RequestContext());
        $expected[] = $result = $matcher->match($path);
        $traces[] = $trace = $debug->getTraces($path);
        if (['entry'.$i, '19'] !== [$result['_route'], $result['id']] || TraceableUrlMatcher::ROUTE_MATCHES !== $trace[0]['level']) {
            throw new LogicException('Unexpected expression match.');
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $index = $i % $width;
        if ($matchers[$index]->match($paths[$index]) !== $expected[$index]) {
            throw new LogicException('Unexpected repeated match.');
        }
    }
    $timings['expression match '.$label] = (hrtime(true) - $start) / $iterations;

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $index = $i % $width;
        if ($debuggers[$index]->getTraces($paths[$index]) !== $traces[$index]) {
            throw new LogicException('Unexpected expression trace.');
        }
    }
    $timings['expression trace '.$label] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
