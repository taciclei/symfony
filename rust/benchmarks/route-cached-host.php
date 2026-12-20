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
$context = new RequestContext('', 'HEAD', 'shop.team.example.org', 'https');
foreach (['first', 'after', 'fallback'] as $kind) {
    foreach ([1, 4, 16, 32] as $width) {
        $routes = new RouteCollection();
        $target = new Route('/news', ['page' => 1], host: '{tenant}.{zone}.example.org', schemes: ['https'], methods: ['GET']);
        if ('first' === $kind) {
            $routes->add('entry', $target);
        }
        for ($i = 0; $i < $width; ++$i) {
            $routes->add('other'.$i, new Route('/news', host: '{name}.team.site'.$i.'.org'));
        }
        if ('after' === $kind) {
            $routes->add('entry', $target);
        }
        $routes->add('fallback', new Route('/news'));
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        $expected = 'fallback' === $kind ? ['_route' => 'fallback'] : ['_route' => 'entry', 'page' => 1, 'tenant' => 'shop', 'zone' => 'team'];
        if ($matcher->match('/news') !== $expected) {
            throw new LogicException('Unexpected selection for '.$kind.' '.$width);
        }

        $count = max(2, intdiv($iterations, 'first' === $kind ? 1 : $width));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $matcher->match('/news');
        }
        $timings['cached host '.$kind.' '.$width] = (hrtime(true) - $start) / $count;
        if ($actual !== $expected) {
            throw new LogicException('Unexpected final selection for '.$kind.' '.$width);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
