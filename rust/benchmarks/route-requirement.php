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
    'plain' => ['\d+', '\d+'],
    'caret' => ['^[a-z]+', '[a-z]+'],
    'dollar' => ['[a-z]+$', '[a-z]+'],
    'both' => ['^\d+$', '\d+'],
    'absolute' => ['\A\d+\z', '\d+'],
    'mixed' => ['\Afoo$', 'foo'],
    'inner' => ['x\zy\z', 'x\zy\z'],
    'binary' => ["^\0\xff$", "\0\xff"],
    'wide' => [str_repeat('[a-z]', 60), str_repeat('[a-z]', 60)],
] as $name => [$pattern, $expected]) {
    foreach (['require' => static fn () => $route->setRequirement('item', $pattern), 'add' => static fn () => $route->addRequirements(['item' => $pattern])] as $op => $call) {
        if ($call()->getRequirement('item') !== $expected) {
            throw new LogicException('Unexpected requirement for '.$name);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $call();
        }
        $timings[$op.' '.$name] = (hrtime(true) - $start) / $iterations;
        if ($actual->getRequirement('item') !== $expected) {
            throw new LogicException('Unexpected requirement for '.$name);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
