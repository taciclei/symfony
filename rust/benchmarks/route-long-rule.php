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
foreach ([33, 63, 64, 200, 255, 256, 257, 1024, 4096, 65536] as $len) {
    $text = substr(str_repeat("aBZ2\0\xff", 1 + intdiv($len, 6)), 0, $len);
    $saved = $text;
    $input = ['rule' => $text];
    $count = max(1, intdiv($iterations, 1 + intdiv($len, 512)));
    foreach (['methods' => static fn () => $route->setMethods($input), 'schemes' => static fn () => $route->setSchemes($input)] as $op => $call) {
        $read = 'methods' === $op ? 'getMethods' : 'getSchemes';
        $expected = array_map('methods' === $op ? 'strtoupper' : 'strtolower', (array) $input);
        if ($call()->$read() !== $expected) {
            throw new LogicException('Unexpected rules for '.$len);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $call();
        }
        $timings[$op.' bytes '.$len] = (hrtime(true) - $start) / $count;
        if ($actual->$read() !== $expected || $saved !== $input['rule']) {
            throw new LogicException('Unexpected rules for '.$len);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
