<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Exception\RouteCircularReferenceException;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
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

foreach ([RouteCollection::class, Route::class, CompiledUrlGeneratorDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
$route = new Route('/before');
foreach ([0, 1, 2, 4, 8, 32, 128, 512] as $size) {
    $collection = new RouteCollection();
    $collection->add('route0', $route);
    for ($i = 1; $i <= $size; ++$i) {
        $collection->addAlias('route'.$i, 'route'.($i - 1));
        $collection->addAlias('absent'.$i, 'absent'.($i - 1));
    }
    foreach (['route' => $route, 'absent' => null] as $prefix => $expected) {
        $name = $prefix.$size;
        if ($collection->get($name) !== $expected) {
            throw new LogicException('Unexpected alias target.');
        }
        $count = max(10, intdiv($iterations, max(1, intdiv($size * $size, 128))));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $collection->get($name);
        }
        $timings[$prefix.' chain '.$size] = (hrtime(true) - $start) / $count;
        if ($actual !== $expected) {
            throw new LogicException('Unexpected final alias target.');
        }
    }
}
foreach ([2, 4, 8, 32, 128, 512] as $size) {
    $collection = new RouteCollection();
    $names = [];
    for ($i = 0; $i < $size; ++$i) {
        $names[] = 'route'.$i;
        $collection->addAlias('route'.$i, 'route'.(($i + 1) % $size));
    }
    $names[] = 'route0';
    $message = 'Circular reference detected for route "route0", path: "'.implode(' -> ', $names).'".';
    $call = static function () use ($collection) {
        try {
            $collection->get('route0');
            throw new LogicException('Expected circular route alias.');
        } catch (RouteCircularReferenceException $e) {
            return $e->getMessage();
        }
    };
    if ($message !== $call()) {
        throw new LogicException('Unexpected alias cycle.');
    }
    $count = max(10, intdiv($iterations, max(4, intdiv($size * $size, 128))));
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $call();
    }
    $timings['cycle '.$size] = (hrtime(true) - $start) / $count;
    if ($actual !== $message) {
        throw new LogicException('Unexpected final alias cycle.');
    }
}

foreach ([2, 8, 32, 128] as $size) {
    $collection = new RouteCollection();
    $collection->add('route0', $route);
    for ($i = 1; $i <= $size; ++$i) {
        $collection->addAlias('route'.$i, 'route'.($i - 1));
    }
    $dumper = new CompiledUrlGeneratorDumper($collection);
    $expected = $dumper->getCompiledRoutes()['route0'];
    $all = $dumper->getCompiledAliases();
    if (count($all) !== $size || $all['route'.$size] !== $expected) {
        throw new LogicException('Unexpected compiled aliases.');
    }
    $count = max(4, intdiv($iterations, $size * $size));
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $dumper->getCompiledAliases();
    }
    $timings['compile aliases '.$size] = (hrtime(true) - $start) / $count;
    if ($actual !== $all) {
        throw new LogicException('Unexpected final compiled aliases.');
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
