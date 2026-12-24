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
    'root' => ['/', '/', '', [], 'GET', 0],
    'fixed' => ['/news', '/news', '', ['GET'], 'GET', 0],
    'variable' => ['/news/{id}', '/news/42', '', ['GET'], 'GET', 0],
    'head' => ['/news/{id}', '/news/42', '', ['GET'], 'HEAD', 0],
    'explicit head' => ['/news', '/news', '', ['HEAD'], 'HEAD', 0],
    'custom' => ['/news', '/news', '', ['POST', 'PURGE'], 'PURGE', 0],
    'host' => ['/news', '/news', 'shop.test', ['GET'], 'GET', 0],
    'tenant' => ['/news/{id}', '/news/42', '{tenant}.test', [], 'GET', 0],
    'slash' => ['/news/', '/news/', '', [], 'GET', 0],
    'one rejection' => ['/news', '/news', '', ['GET'], 'GET', 1],
    'several rejections' => ['/news', '/news', '', ['GET'], 'HEAD', 4],
    'host rejections' => ['/news/{id}', '/news/42', '{tenant}.test', [], 'GET', 3],
] as $case => [$pattern, $path, $host, $methods, $method, $skip]) {
    $routes = new RouteCollection();
    for ($i = 0; $i < $skip; ++$i) {
        $routes->add('previous'.$i, new Route($pattern, host: $host, methods: ['POST', 'PUT']));
    }
    $routes->add('right', new Route($pattern, ['_controller' => 'store'], host: $host, methods: $methods));
    $context = new RequestContext(method: $method, host: 'shop.test');
    $matcher = new UrlMatcher($routes, $context);
    $trace = new TraceableUrlMatcher($routes, $context);
    $expected = $matcher->match($path);
    $steps = $trace->getTraces($path);
    if ('right' !== $expected['_route'] || 'store' !== $expected['_controller'] || count($steps) !== 1 + $skip || 'right' !== $steps[$skip]['name']) {
        throw new LogicException('Unexpected routing result for '.$case);
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $matcher->match($path);
    }
    $timings['match requirements regular '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $actual) {
        throw new LogicException('Changed match for '.$case);
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $trace->getTraces($path);
    }
    $timings['match requirements trace '.$case] = (hrtime(true) - $start) / $iterations;
    if ($steps !== $actual) {
        throw new LogicException('Changed trace for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
