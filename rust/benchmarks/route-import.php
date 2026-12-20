<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Resource\FileResource;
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

$resource = new FileResource(__FILE__);
$timings = [];
foreach ([1, 4, 16, 64, 256, 1024] as $size) {
    $left = new RouteCollection();
    $right = new RouteCollection();
    $overlap = new RouteCollection();
    $tracked = new RouteCollection();
    $tracked->addResource($resource);
    $aliased = new RouteCollection();
    $ranked = new RouteCollection();
    for ($i = 0; $i < $size; ++$i) {
        $route = new Route('/item/'.$i);
        $left->add('left_'.$i, $route);
        $tracked->add('left_'.$i, $route);
        $aliased->add('left_'.$i, $route);
        $ranked->add('left_'.$i, $route, $i % 3 + 1);
        $right->add('right_'.$i, $route);
        $overlap->add(($i % 2 ? 'right_' : 'left_').$i, new Route('/new/'.$i));
    }

    $alias = $aliased->addAlias('link', 'left_0');
    $iterationsForSize = max(1, intdiv($iterations, max(1, intdiv($size, 4))));
    $expected = $left->all() + $right->all();
    $duplicates = $left->all();
    foreach ($overlap->all() as $key => $route) {
        unset($duplicates[$key]);
        $duplicates[$key] = $route;
    }
    foreach ([
        'single' => [[$left], $left->all()],
        'disjoint' => [[$left, $right], $expected],
        'overlap' => [[$left, $overlap], $duplicates],
        'resource' => [[$tracked], $left->all()],
        'alias' => [[$aliased], $left->all()],
        'priority' => [[$ranked], $ranked->all()],
    ] as $case => [$imports, $routes]) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterationsForSize; ++$i) {
            $result = new RouteCollection();
            foreach ($imports as $import) {
                $result->addCollection($import);
            }
        }
        $timings['import '.$case.' '.$size] = (hrtime(true) - $start) / $iterationsForSize;
        if ($result->all() !== $routes || ('alias' === $case ? ['link' => $alias] : []) !== $result->getAliases()
            || ('resource' === $case ? [$resource] : []) !== $result->getResources()
            || ('priority' === $case ? 1 : null) !== $result->getPriority('left_0')) {
            throw new LogicException('Unexpected import order or identity for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
