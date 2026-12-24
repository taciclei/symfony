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
foreach ([1, 4, 16, 64, 256, 1024] as $size) {
    $left = new RouteCollection();
    $right = new RouteCollection();
    $overlap = new RouteCollection();
    $ranked = new RouteCollection();
    for ($i = 0; $i < $size; ++$i) {
        $left->addAlias('left_'.$i, 'external_'.$i);
        $right->addAlias('right_'.$i, 'external_'.$i);
        $overlap->addAlias(($i % 2 ? 'right_' : 'left_').$i, 'other_'.$i);
        $ranked->add('left_'.$i, new Route('/item/'.$i), $i % 3 + 1);
    }
    $iterationsForSize = max(1, intdiv($iterations, max(1, intdiv($size, 4))));
    $aliases = $left->getAliases();
    $routes = $ranked->all();
    $duplicates = $aliases;
    foreach ($overlap->getAliases() as $key => $alias) {
        unset($duplicates[$key]);
        $duplicates[$key] = $alias;
    }
    foreach ([
        'single' => [[$left], $aliases, []],
        'disjoint' => [[$left, $right], $aliases + $right->getAliases(), []],
        'overlap' => [[$left, $overlap], $duplicates, []],
        'hide' => [[$ranked, $left], $aliases, []],
        'restore' => [[$left, $ranked], [], $routes],
    ] as $case => [$imports, $expectedAliases, $expectedRoutes]) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterationsForSize; ++$i) {
            $result = new RouteCollection();
            foreach ($imports as $import) {
                $result->addCollection($import);
            }
        }
        $timings['import aliases '.$case.' '.$size] = (hrtime(true) - $start) / $iterationsForSize;
        if ($result->all() !== $expectedRoutes || $result->getAliases() !== $expectedAliases
            || ('restore' === $case ? 1 : null) !== $result->getPriority('left_0')) {
            throw new LogicException('Unexpected alias order, priority or identity for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
