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
    'root' => ['/', '/'],
    'absolute' => ['/shop/{id}', '/shop/{id}'],
    'relative' => ['shop/{id}', '/shop/{id}'],
    'slashes' => ['///shop/{id}', '/shop/{id}'],
    'empty' => ['', '/'],
    'spaces' => ["\x00\t /shop \n", '/shop'],
    'binary' => ["/\xff\0b/", "/\xff\0b/"],
    'wide' => ['/'.str_repeat('dir/', 80), '/'.str_repeat('dir/', 80)],
    'inline' => ['/article/{id<\d+>?1}', '/article/{id}'],
] as $name => [$pattern, $expected]) {
    foreach (['path' => static fn () => $route->setPath($pattern), 'new' => static fn () => new Route($pattern)] as $op => $call) {
        if ($call()->getPath() !== $expected) {
            throw new LogicException('Unexpected route path for '.$name);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $call();
        }
        $timings[$op.' '.$name] = (hrtime(true) - $start) / $iterations;
        if ($actual->getPath() !== $expected) {
            throw new LogicException('Unexpected route path for '.$name);
        }
    }
}

foreach ([
    'absent' => [null, ''],
    'empty' => ['', ''],
    'name' => ['api.example.test', 'api.example.test'],
    'variable' => ['{tenant}.example.test', '{tenant}.example.test'],
    'inline' => ['{tenant<\w+>?a}.example.test', '{tenant}.example.test'],
] as $name => [$pattern, $expected]) {
    $call = static fn () => $route->setHost($pattern);
    if ($call()->getHost() !== $expected) {
        throw new LogicException('Unexpected route host for '.$name);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $call();
    }
    $timings['host '.$name] = (hrtime(true) - $start) / $iterations;
    if ($actual->getHost() !== $expected) {
        throw new LogicException('Unexpected route host for '.$name);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
