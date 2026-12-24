<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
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

foreach ([RouteCollection::class, Route::class, UrlMatcher::class, TraceableUrlMatcher::class, CompiledUrlMatcher::class, CompiledUrlMatcherDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
foreach (['plain' => '', 'host' => 'shop.demo.example.org', 'vars' => '{shop}.demo.example.org', 'mixed' => 'shop.{tenant}.example.org'] as $label => $host) {
    foreach ([0, 8, 32] as $width) {
        if ('plain' === $label && $width) {
            continue;
        }

        foreach (['static', 'dynamic'] as $type) {
            $query = 'static' === $type ? '/news' : '/news/42';
            $path = 'static' === $type ? '/news' : '/news/{id}';
            $routes = new RouteCollection();
            $context = new RequestContext('', 'GET', 'shop.demo.example.org', 'https');
            for ($i = 0; $i < $width; ++$i) {
                $routes->add('wrong'.$i, new Route($path, host: 'v'.$i.'.demo.example.org'));
            }
            $routes->add('right', new Route($path, host: $host));
            $match = new UrlMatcher($routes, $context);
            $trace = new TraceableUrlMatcher($routes, $context);
            $compiled = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
            $expected = $match->match($query);
            $traces = $trace->getTraces($query);
            $result = $compiled->match($query);
            if ('right' !== $expected['_route'] || $expected != $result || count($traces) !== $width + 1 || 'right' !== $traces[$width]['name']) {
                throw new RuntimeException('Unexpected selection.');
            }

            $count = max(2, intdiv($iterations, $width + 1));
            foreach (['match' => $match, 'compiled' => $compiled] as $name => $matcher) {
                $limit = 'compiled' === $name ? $iterations : $count;
                $start = hrtime(true);
                for ($i = 0; $i < $limit; ++$i) {
                    $actual = $matcher->match($query);
                }
                $timings['host '.$name.' '.$label.' '.$type.' '.$width] = (hrtime(true) - $start) / $limit;
                if ($actual !== ('compiled' === $name ? $result : $expected)) {
                    throw new RuntimeException('Changed match.');
                }
            }

            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = $trace->getTraces($query);
            }
            $timings['host trace '.$label.' '.$type.' '.$width] = (hrtime(true) - $start) / $count;
            if ($actual !== $traces) {
                throw new RuntimeException('Changed trace.');
            }
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
