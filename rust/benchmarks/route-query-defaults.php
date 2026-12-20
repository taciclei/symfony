<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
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

foreach ([RouteCollection::class, Route::class, UrlGenerator::class, CompiledUrlGenerator::class, CompiledUrlGeneratorDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$routes = new RouteCollection();
$routes->add('index', new Route('/news'));
$routes->add('entry', new Route('/news/{id}', ['size' => 10, 'order' => 'desc', '_controller' => 'show']));
$context = new RequestContext();
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$cases = [
    'one' => ['index', ['page' => 42], '/news?page=42'],
    'many' => ['index', ['a' => '1', 'b' => 2, 'c' => 'three', 'd' => false], '/news?a=1&b=2&c=three&d=0'],
    'disjoint' => ['entry', ['id' => 1, 'page' => 42], '/news/1?page=42'],
    'same' => ['entry', ['id' => 1, 'size' => 10], '/news/1'],
    'loose' => ['entry', ['id' => 1, 'size' => '010'], '/news/1'],
    'changed' => ['entry', ['id' => 1, 'size' => '20'], '/news/1?size=20'],
    'mixed' => ['entry', ['id' => 1, 'page' => 2, 'order' => 'desc'], '/news/1?page=2'],
    'explicit' => ['entry', ['id' => 1, 'q' => 'search', '_query' => ['q' => 'other']], '/news/1?q=other'],
    'fragment' => ['entry', ['id' => 1, 'q' => 'other', '_fragment' => 'here'], '/news/1?q=other#here'],
    'numeric' => ['entry', ['id' => 1, 0 => 'a', 2 => 'c'], '/news/1?0=a&2=c'],
    'nested' => ['entry', ['id' => 1, 'q' => ['page' => 1]], '/news/1?q%5Bpage%5D=1'],
    'empty' => ['entry', ['id' => 1], '/news/1'],
];

$timings = [];
foreach ($generators as $kind => $generator) {
    foreach ($cases as $case => [$name, $parameters, $expected]) {
        if ($expected !== $generator->generate($name, $parameters)) {
            throw new RuntimeException('Unexpected URL for '.$case);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $generator->generate($name, $parameters);
        }
        $timings['query defaults '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $actual) {
            throw new RuntimeException('Changed URL for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
