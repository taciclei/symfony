<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\UrlMatcher;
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

foreach ([RouteCollection::class, Route::class, UrlMatcher::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
$routes = new RouteCollection();
$matcher = new class($routes, new RequestContext()) extends UrlMatcher {
    public function capture(array $values, array $defaults): array
    {
        return $this->mergeDefaults($values, $defaults);
    }
};
$attrs = ['_route' => 'show', 'id' => null, '_controller' => 'item'];
$wide = [];
for ($i = 0; $i < 32; ++$i) {
    $wide['key'.$i] = $i;
}
$host = [0 => 'www.acme.org', 'sub' => 'www', 1 => 'www', 'org' => 'acme', 2 => 'acme'];
$matches = [0 => '/item/12', 'id' => '12', 1 => '12', 'page' => null, 2 => null, '_route' => 'item'];
foreach ([
    'empty' => [[], $attrs],
    'numbers' => [['x', 1, 2], $attrs],
    'null' => [['id' => null, 'page' => null], $attrs],
    'new' => [['_route' => 'item'], []],
    'replace' => [['id' => '12'], $attrs],
    'binary' => [["a\0\xff" => false, '01' => '', '1' => true], $attrs],
    'host' => [$host, $attrs],
    'path' => [$matches, $attrs],
    'both' => [array_replace($matches, $host), $attrs],
    'wide' => [$wide, []],
    'collisions' => [$wide, $wide],
] as $name => [$params, $defaults]) {
    $expected = $defaults;
    foreach ($params as $key => $value) {
        if (!is_int($key) && null !== $value) {
            $expected[$key] = $value;
        }
    }

    if ($matcher->capture($params, $defaults) !== $expected) {
        throw new LogicException('Unexpected captures for '.$name);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $matcher->capture($params, $defaults);
    }
    $timings['capture '.$name] = (hrtime(true) - $start) / $iterations;
    if ($actual !== $expected) {
        throw new LogicException('Unexpected final captures for '.$name);
    }
}

foreach (['page' => '/', 'item' => '/item/{id}', 'news' => '/{category}/{slug}/{page}'] as $name => $pattern) {
    $routes->add($name, new Route($pattern, ['_controller' => $name, 'page' => 1]));
}

foreach ([
    'page' => ['/', ['_controller' => 'page', 'page' => 1, '_route' => 'page']],
    'item' => ['/item/3', ['_controller' => 'item', 'page' => 1, 'id' => '3', '_route' => 'item']],
    'news' => ['/culture/books/2', ['_controller' => 'news', 'page' => '2', 'category' => 'culture', 'slug' => 'books', '_route' => 'news']],
] as $name => [$path, $expected]) {
    if ($matcher->match($path) !== $expected) {
        throw new LogicException('Unexpected match for '.$name);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $matcher->match($path);
    }
    $timings['match '.$name] = (hrtime(true) - $start) / $iterations;
    if ($actual !== $expected) {
        throw new LogicException('Unexpected final match for '.$name);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
