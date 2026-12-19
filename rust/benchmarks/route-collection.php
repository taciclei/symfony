<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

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

foreach ([RouteCollection::class, Route::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
foreach ([1, 2, 8, 32, 256, 1024] as $size) {
    $collection = new RouteCollection();
    $groups = [];
    for ($i = 0; $i < $size; ++$i) {
        $name = match ($i % 4) {
            0 => (string) $i,
            1 => '0'.$i,
            default => 'product_'.$i,
        };
        $priority = ($i * 7) % 17 - 8;
        $collection->add($name, $route = new Route('/product/'.$i), $priority);
        $groups[$priority][$name] = $route;
    }
    krsort($groups, \SORT_NUMERIC);
    $expected = [];
    foreach ($groups as $routes) {
        $expected += $routes;
    }

    $count = max(10, intdiv($iterations, max(1, intdiv($size, 8))));
    foreach (['all' => static fn () => $collection->all(), 'iterate' => static fn () => $collection->getIterator()->getArrayCopy()] as $case => $read) {
        if ($expected !== $read()) {
            throw new LogicException('Wrong route order or identity.');
        }
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $read();
        }
        $timings[$case.' '.$size] = (hrtime(true) - $start) / $count;
        if ($actual !== $expected) {
            throw new LogicException('Repeated reads changed route order.');
        }
    }

    $replace = static function () use ($collection, $route): array {
        $collection->add('new', $route, 9);

        return $collection->all();
    };
    $expected = ['new' => $route] + $expected;
    if ($expected !== $replace()) {
        throw new LogicException('A replacement lost its priority.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $replace();
    }
    $timings['replace '.$size] = (hrtime(true) - $start) / $count;
    if ($expected !== $actual) {
        throw new LogicException('Repeated replacements changed route order.');
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
