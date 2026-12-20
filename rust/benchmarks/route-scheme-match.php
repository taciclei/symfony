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
$checks = [
    'hit' => ['https', ['https']],
    'case' => ['HTTPS', ['https']],
    'http' => ['http', ['https']],
    'empty' => ['http', []],
    'late' => ['hTtPs', ['wss', 'ftp', 'file', 'http', 'https']],
    'custom' => ['WEB+App', ['http', 'web+app']],
    'wide' => [str_repeat('HTtPs-', 32), [str_repeat('https-', 32)]],
];
foreach ($checks as $key => [$query, $allowed]) {
    $route = new Route('/a', schemes: $allowed);
    $expected = in_array(strtolower($query), $allowed, true);
    for ($i = 0; $i < 30; ++$i) {
        if ($expected !== $route->hasScheme($query)) {
            throw new RuntimeException('Unexpected scheme.');
        }
    }

    $count = $iterations * 10;
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $answer = $route->hasScheme($query);
    }
    $timings['scheme check '.$key] = (hrtime(true) - $start) / $count;
    if ($answer !== $expected) {
        throw new RuntimeException('Changed result.');
    }
}

foreach (['http', 'https', 'wss'] as $scheme) {
    foreach ([0, 1, 8, 32] as $width) {
        $routes = new RouteCollection();
        $context = new RequestContext('', 'GET', 'demo.example.com', $scheme);
        for ($i = 0; $i < $width; ++$i) {
            $routes->add('wrong'.$i, new Route('/news/{id}', schemes: ['ftp', 'file', 'custom']));
        }
        $routes->add('right', new Route('/news/{id}', schemes: [$scheme]));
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
        $timings['scheme match '.$scheme.' '.$width] = (hrtime(true) - $start) / $count;
        if ($actual !== $expected) {
            throw new RuntimeException('Changed match.');
        }

        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $trace->getTraces('/news/42');
        }
        $timings['scheme trace '.$scheme.' '.$width] = (hrtime(true) - $start) / $count;
        if ($actual !== $traces) {
            throw new RuntimeException('Changed trace.');
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
