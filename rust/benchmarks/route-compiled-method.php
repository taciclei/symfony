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

foreach ([RouteCollection::class, Route::class, CompiledUrlMatcher::class, CompiledUrlMatcherDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
foreach (['static' => '/news', 'dynamic' => '/news/{id}'] as $label => $path) {
    $query = str_replace('{id}', '42', $path);
    foreach (['GET', 'HEAD', 'POST', 'PROPFIND'] as $method) {
        foreach ([0, 1, 8, 32] as $width) {
            $routes = new RouteCollection();
            $context = new RequestContext('', $method, 'demo.example.com', 'https');
            for ($i = 0; $i < $width; ++$i) {
                $routes->add('wrong'.$i, new Route($path, methods: ['PUT', 'DELETE', 'OPTIONS']));
            }
            $routes->add('right', new Route($path, methods: ['HEAD' === $method ? 'GET' : $method]));
            $compiled = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
            $expected = $compiled->match($query);
            if ('right' !== $expected['_route'] || ('dynamic' === $label && '42' !== $expected['id'])) {
                throw new RuntimeException('Unexpected selection.');
            }

            $count = max(2, intdiv($iterations, 1 + intdiv($width, 8)));
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = $compiled->match($query);
            }
            $timings['compiled method '.$label.' '.$method.' '.$width] = (hrtime(true) - $start) / $count;
            if ($actual !== $expected) {
                throw new RuntimeException('Changed match.');
            }
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
