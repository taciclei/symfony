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

$split = new ReflectionMethod(CompiledUrlMatcherDumper::class, 'groupStaticRoutes');
$timings = [];
foreach ([
    'first batch' => [8, 8],
    'short' => [16, 16],
    'many' => [64, 32],
    'large' => [128, 64],
    'few static' => [32, 4],
    'many static' => [16, 96],
    'long' => [32, 24],
    'unicode' => [24, 24],
    'binary' => [32, 32],
    'slash' => [16, 24],
    'late' => [48, 16],
    'middle' => [64, 24],
    'methods' => [36, 24],
    'host' => [36, 24],
    'reject' => [32, 24],
    'priority' => [24, 24],
] as $case => [$before, $after]) {
    $base = match ($case) {
        'long' => str_repeat('/catalogue', 12),
        'unicode' => '/東京',
        'binary' => "/\xff",
        default => '/shop',
    };
    $options = 'unicode' === $case ? ['utf8' => true] : [];
    $overlap = match ($case) {
        'middle' => intdiv($before, 2),
        'late', 'reject', 'host', 'methods' => $before - 1,
        default => null,
    };
    $routes = new RouteCollection();
    for ($i = 0; $i < $before; ++$i) {
        $prefix = $i === $overlap ? '/item' : '/page'.$i;
        $rules = 'reject' === $case ? ['id' => '[a-z]+'] : [];
        $host = 'host' === $case ? 'admin.test' : '';
        $route = new Route($base.$prefix.'/{id}', [], $rules, $options, $host, [], 'methods' === $case ? ['POST'] : []);
        $routes->add('dynamic_'.$i, $route, 'priority' === $case ? 2 : 0);
    }
    for ($i = 0; $i < $after; ++$i) {
        $route = new Route($base.'/item/'.$i.('slash' === $case ? '/' : ''), [], [], $options, 'host' === $case ? 'public.test' : '');
        $routes->add('static_'.$i, $route);
    }

    $dumper = new CompiledUrlMatcherDumper($routes);
    [$fixed, $dynamic] = $split->invoke($dumper, $routes);
    $runs = max(1, intdiv($iterations, $before + $after));
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $actual = $split->invoke($dumper, $routes);
    }
    $timings['static conflict '.$case] = (hrtime(true) - $start) / $runs;
    if ($actual[0] !== $fixed || $actual[1]->all() !== $dynamic->all()) {
        throw new RuntimeException('Unexpected grouping for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
