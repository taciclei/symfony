<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Router;

[, , , , , $app, $iterations] = $argv;
$iterations = (int) $iterations;
if ($iterations < 1 || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new LogicException('Expected positive iterations with OPcache enabled.');
}

// The first run builds both route caches and verifies the cold responses.
ob_start();
require $app.'/shop.php';
$expected = json_decode(ob_get_clean(), true, flags: \JSON_THROW_ON_ERROR);
$components = realpath($app.'/../../src/Symfony/Component');
foreach ([EventDispatcher::class, Request::class, HttpKernel::class, Router::class, ContainerBuilder::class] as $class) {
    if (!$components || !str_starts_with((new ReflectionClass($class))->getFileName(), $components.'/')) {
        throw new LogicException(sprintf('Unexpected source for "%s".', $class));
    }
}

$total = 0;
for ($i = -3; $i < $iterations; ++$i) {
    $manager = products();
    $start = hrtime(true);
    $actual = exercise($dir, $manager, 'produits', 'articles', 0);
    $elapsed = hrtime(true) - $start;
    if ($expected !== $actual) {
        throw new LogicException('The warmed storefront differs from the cold one.');
    }
    if ($i >= 0) {
        $total += $elapsed;
    }
    $manager->getConnection()->close();
    unset($manager);
    gc_collect_cycles();
}

echo json_encode([$total / $iterations, $expected], \JSON_THROW_ON_ERROR);
