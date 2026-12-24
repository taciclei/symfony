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
$route = new Route('/before');
foreach ([
    'empty' => [],
    'single' => 'get',
    'upper' => 'GET',
    'list' => ['GET', 'POST'],
    'lower' => ['get', 'post'],
    'mixed' => ['Get', 'PoSt', 'PUT', 'DeLeTe'],
    'keys' => ['a' => 'aBc', 42 => 'GET', 8 => 'Mixed'],
    'binary' => ["\x00A\xfe", "\xffa"],
    'wide' => [str_repeat('aB', 100)],
    'eight' => array_fill(0, 8, 'aBc'),
    'many' => array_fill(0, 64, 'aBc'),
] as $name => $input) {
    foreach (['methods' => static fn () => $route->setMethods($input), 'schemes' => static fn () => $route->setSchemes($input)] as $op => $call) {
        $read = 'methods' === $op ? 'getMethods' : 'getSchemes';
        $expected = array_map('methods' === $op ? 'strtoupper' : 'strtolower', (array) $input);
        if ($call()->$read() !== $expected) {
            throw new LogicException('Unexpected rules for '.$name);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $call();
        }
        $timings[$op.' '.$name] = (hrtime(true) - $start) / $iterations;
        if ($actual->$read() !== $expected) {
            throw new LogicException('Unexpected rules for '.$name);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
