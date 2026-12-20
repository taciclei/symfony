<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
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

if (!str_starts_with((new ReflectionClass(CompiledUrlMatcherDumper::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected routing source.');
}

$timings = [];
foreach ([
    'pair' => 2,
    'small' => 4,
    'static' => 16,
    'large' => 96,
    'shared' => 32,
    'binary' => 8,
    'utf8' => 16,
    'defaults' => 32,
    'methods' => 24,
    'priorities' => 16,
    'requirements' => 16,
    'optional' => 12,
    'dynamic' => 32,
    'localized' => 24,
    'mixed' => 32,
    'dump' => 64,
] as $case => $size) {
    $routes = new RouteCollection();
    for ($i = 0; $i < $size; ++$i) {
        $route = match ($case) {
            'shared' => new Route('/blog/item/'.($i % 4)),
            'binary' => new Route("/catalogue/\xff/".$i),
            'utf8' => new Route('/東京/café/'.$i, options: ['utf8' => true]),
            'defaults' => new Route('/pages/'.$i, ['_controller' => 'Article::read', 'page' => $i]),
            'methods' => new Route('/blog/'.intdiv($i, 2), methods: [$i % 2 ? 'GET' : 'POST']),
            'requirements' => new Route('/items/'.$i.'/{id}', [], ['id' => '\d+']),
            'optional' => new Route('/posts/'.$i.'/{page}', ['page' => 1]),
            'dynamic' => new Route('/items/'.$i.'/{slug}'),
            'localized' => new Route('/fr/blog/'.$i, ['_locale' => 'fr']),
            'mixed', 'dump' => new Route('/shop/'.$i.($i % 2 ? '/{id}' : '')),
            default => new Route('/resources/'.$i),
        };
        $routes->add('route_'.$i, $route, 'priorities' === $case ? $i % 5 : 0);
    }
    $dumper = new CompiledUrlMatcherDumper($routes);
    $forDump = 'dump' === $case;
    $expected = $dumper->getCompiledRoutes($forDump);
    $runs = max(1, intdiv($iterations, $size));
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $actual = $dumper->getCompiledRoutes($forDump);
    }
    $timings['host tree '.$case] = (hrtime(true) - $start) / $runs;
    if ($expected !== $actual || $actual[0]) {
        throw new RuntimeException('Unexpected matcher output for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
