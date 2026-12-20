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
foreach (['GET', 'HEAD', 'PATCH', 'PROPFIND'] as $method) {
    foreach ([0, 1, 8, 32] as $width) {
        $routes = new RouteCollection();
        $context = new RequestContext('', $method, 'demo.example.com', 'https');
        for ($i = 0; $i < $width; ++$i) {
            $routes->add('wrong'.$i, new Route('/news/{id}', methods: ['POST', 'PUT', 'DELETE', 'OPTIONS']));
        }
        $routes->add('right', new Route('/news/{id}', methods: ['HEAD' === $method ? 'GET' : $method]));
        $match = new UrlMatcher($routes, $context);
        $trace = new TraceableUrlMatcher($routes, $context);
        $expected = $match->match('/news/42');
        $traces = $trace->getTraces('/news/42');
        if ('right' !== $expected['_route'] || '42' !== $expected['id'] || count($traces) !== $width + 1 || 'right' !== $traces[$width]['name']) {
            throw new RuntimeException('Unexpected selection.');
        }

        $count = max(2, intdiv($iterations, $width + 1));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $match->match('/news/42');
        }
        $timings['method match '.$method.' '.$width] = (hrtime(true) - $start) / $count;
        if ($actual !== $expected) {
            throw new RuntimeException('Changed match.');
        }

        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $trace->getTraces('/news/42');
        }
        $timings['method trace '.$method.' '.$width] = (hrtime(true) - $start) / $count;
        if ($actual !== $traces) {
            throw new RuntimeException('Changed trace.');
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
