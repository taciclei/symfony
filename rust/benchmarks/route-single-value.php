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
foreach ([
    'integer' => [0, 1],
    'string' => ['a', 'b'],
    'flag' => [true, false],
    'mixed' => ['active', null],
    'list' => [[1], [2]],
] as $label => [$a, $b]) {
    $left = ['item' => $a];
    $right = ['item' => $b];
    $route = new Route('/blog', ['item' => 'start'], [], ['item' => 'start']);
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $route->addDefaults($i % 2 ? $right : $left);
    }
    $timings['replace default '.$label] = (hrtime(true) - $start) / $iterations;
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $route->addOptions($i % 2 ? $right : $left);
    }
    $timings['replace option '.$label] = (hrtime(true) - $start) / $iterations;
    $expected = $iterations % 2 ? $a : $b;
    if (['item' => $expected] !== $route->getDefaults() || $expected !== $route->getOptions()['item']) {
        throw new LogicException('Unexpected replacement for '.$label);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
