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
$context = new RequestContext('', 'GET', 'shop.team.example.org');
foreach ([
    'first' => ['{tenant}.team.example.org', ['tenant' => 'shop']],
    'middle' => ['shop.{site}.example.org', ['site' => 'team']],
    'pair' => ['{tenant}.{site}.example.org', ['tenant' => 'shop', 'site' => 'team']],
    'triple' => ['{tenant}.{site}.{zone}.org', ['tenant' => 'shop', 'site' => 'team', 'zone' => 'example']],
] as $kind => [$host, $captures]) {
    foreach (['append' => [], 'replace' => array_fill_keys(array_keys($captures), 'old'), 'mixed' => ['site' => null, 'page' => 1]] as $shape => $defaults) {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news', $defaults, host: $host));
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        $expected = array_replace(['_route' => 'entry'] + $defaults, $captures);
        if ($matcher->match('/news') !== $expected) {
            throw new LogicException('Unexpected host captures for '.$kind.' '.$shape);
        }

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $matcher->match('/news');
        }
        $timings['host capture '.$kind.' '.$shape] = (hrtime(true) - $start) / $iterations;
        if ($actual !== $expected) {
            throw new LogicException('Unexpected final captures for '.$kind.' '.$shape);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
