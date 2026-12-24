<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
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

foreach ([UrlGenerator::class, RouteCollection::class, Route::class, RequestContext::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$deep = str_repeat('section/', 48);
$cases = [];
foreach ([
    'sibling' => ['/shop/1', '/shop/2', '2'],
    'parent' => ['/shop/orders/1', '/shop/', '../'],
    'directory' => ['/shop/1', '/shop/', './'],
    'root' => ['/', '/home', 'home'],
    'different' => ['/old/cart/index', '/new/checkout', '../../new/checkout'],
    'unrooted' => ['a/item', 'b/photo', '../b/photo'],
    'empty' => ['//dir/', '', '../../'],
    'double slash' => ['/shop/item', '/shop//item', './/item'],
    'first colon' => ['/shop/item', '/shop/file:1', './file:1'],
    'other colon' => ['/shop/item', '/shop/dir/file:1', 'dir/file:1'],
    'space' => ['/shop/item', '/shop/ item', './ item'],
    'backslash' => ['/shop/item', '/shop/\\item', './\\item'],
    'binary' => ["/\xff/1", "/\xff/\x00x", "./\x00x"],
    'partial' => ['/shop/a/file', '/shop/ab/file', '../ab/file'],
    'deep common' => ['/'.$deep.'a', '/'.$deep.'b', 'b'],
    'deep parent' => ['/'.$deep.'a', '/b', str_repeat('../', 48).'b'],
] as $name => [$base, $target, $expected]) {
    $cases[$name] = [static fn () => UrlGenerator::getRelativePath($base, $target), $expected];
}

$routes = new RouteCollection();
$routes->add('show', new Route('/shop/{id}'));
$routes->add('cart', new Route('/checkout'));
$context = new RequestContext();
$context->setPathInfo('/shop/1');
$generator = new UrlGenerator($routes, $context);
$cases['generate item'] = [static fn () => $generator->generate('show', ['id' => 42], UrlGeneratorInterface::RELATIVE_PATH), '42'];
$cases['generate cart'] = [static fn () => $generator->generate('cart', [], UrlGeneratorInterface::RELATIVE_PATH), '../checkout'];

$timings = [];
foreach ($cases as $name => [$operation, $expected]) {
    if ($expected !== $operation()) {
        throw new LogicException('Wrong relative URL for '.$name);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $operation();
    }
    $timings[$name] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $actual) {
        throw new LogicException('Repeated generation changed '.$name);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
