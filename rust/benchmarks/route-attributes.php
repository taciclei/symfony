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
    'static' => ['/list', '/list', []],
    'single' => ['/a/{id}', '/a/42', ['id' => '42']],
    'pair' => ['/{a}/{b}', '/foo/bar', ['a' => 'foo', 'b' => 'bar']],
    'many' => ['/{a}/{b}/{c}/{d}', '/en/shop/book/001', ['a' => 'en', 'b' => 'shop', 'c' => 'book', 'd' => '001']],
] as $kind => [$pattern, $path, $captures]) {
    foreach (['plain', 'canonical', 'mapping', 'replace'] as $shape) {
        $routes = new RouteCollection();
        $defaults = match ($shape) {
            'canonical' => ['_canonical_route' => 'show', 'page' => 1],
            'replace' => ['_controller' => 'view'] + array_fill_keys(array_keys($captures), null),
            default => [],
        };
        $options = 'mapping' === $shape ? ['mapping' => ['id' => 'item']] : [];
        $routes->add('entry', new Route($pattern, $defaults, [], $options));
        $expected = $defaults;
        unset($expected['_canonical_route']);
        $expected = array_replace($expected, $captures);
        $expected['_route'] = $defaults['_canonical_route'] ?? 'entry';
        if ($options) {
            $expected['_route_mapping'] = $options['mapping'];
        }

        foreach (['match' => UrlMatcher::class, 'trace' => TraceableUrlMatcher::class] as $operation => $type) {
            $matcher = new $type($routes, new RequestContext());
            if ($matcher->match($path) !== $expected) {
                throw new LogicException('Unexpected attributes for '.$kind.' '.$shape);
            }

            if ($matcher instanceof TraceableUrlMatcher) {
                $trace = $matcher->getTraces($path);
                if (TraceableUrlMatcher::ROUTE_MATCHES !== $trace[0]['level'] || 'entry' !== $trace[0]['name']) {
                    throw new LogicException('Unexpected trace for '.$kind.' '.$shape);
                }
                $start = hrtime(true);
                for ($i = 0; $i < $iterations; ++$i) {
                    $actual = $matcher->getTraces($path);
                }
                $elapsed = hrtime(true) - $start;
                if ($actual !== $trace) {
                    throw new LogicException('Trace changed after repeated matches.');
                }
            } else {
                $start = hrtime(true);
                for ($i = 0; $i < $iterations; ++$i) {
                    $actual = $matcher->match($path);
                }
                $elapsed = hrtime(true) - $start;
                if ($actual !== $expected) {
                    throw new LogicException('Attributes changed after repeated matches.');
                }
            }
            $timings['attributes '.$operation.' '.$kind.' '.$shape] = $elapsed / $iterations;
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
