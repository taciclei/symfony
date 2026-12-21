<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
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

if (!str_starts_with((new ReflectionClass(CompiledUrlMatcherDumper::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected routing source.');
}

$routes = new RouteCollection();
$dumper = new CompiledUrlMatcherDumper($routes);
$compile = (new ReflectionMethod($dumper, 'compileRoute'))->getClosure($dumper);
$timings = [];
foreach ([
    'empty' => [[], [], [], null],
    'fixed' => [['_controller' => 'App\Controller\Shop::index'], [], [], null],
    'dynamic' => [['_controller' => 'App\Controller\Shop::show'], [], [], ['id']],
    'host' => [[], [], [], 'shop.test'],
    'get' => [[], ['GET'], [], []],
    'post' => [['_controller' => 'shop'], ['POST'], [], null],
    'methods' => [[], ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'OPTIONS'], [], []],
    'scheme' => [[], [], ['https'], null],
    'both' => [[], ['GET'], ['https'], ['id']],
    'duplicates' => [[], ['GET', 'POST', 'GET'], ['http', 'https', 'http'], null],
    'numeric' => [[], ['0', '01', '-1'], [], []],
    'binary' => [["n\0\xff" => 'key'], ["X\0\xff"], [], []],
    'canonical' => [['_canonical_route' => 'home', '_locale' => 'fr'], [], [], []],
    'localized' => [['_canonical_route' => 'blog', '_controller' => 'shop', '_locale' => 'de'], ['GET'], ['https'], ['slug']],
    'defaults' => [['first' => 1, 'second' => true, 'third' => null, 'fourth' => 'text', 'fifth' => []], [], [], []],
    'nested' => [['_route_mapping' => ['a' => 'alias'], 'id' => 0, 'page' => 2], ['GET'], ['https'], ['a', 'id', 'page']],
] as $case => [$defaults, $methods, $schemes, $vars]) {
    $route = new Route('/page', $defaults, schemes: $schemes, methods: $methods);
    $conditions = ['' => null];
    $expected = $compile($route, 'route', $vars, true, false, $conditions);
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $compile($route, 'route', $vars, true, false, $conditions);
    }
    $timings['matcher entry '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $actual || ['' => null] !== $conditions) {
        throw new RuntimeException('Unexpected matcher entry for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
