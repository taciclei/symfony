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
$routes->add('list', new Route('/news/{page}', ['page' => 1]));
$routes->add('root', new Route('/{page}', ['page' => null]));
$routes->add('required', new Route('/news/{!page}', ['page' => 1]));
$routes->add('article', new Route('/café/{slug}', ['slug' => 'home'], options: ['utf8' => true]));
$routes->add('filter', new Route('/news/{page}', ['page' => 1, '_query' => ['show' => 1]], ['page' => '\d+']));
$context = new RequestContext('/app');
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$shared = array_fill_keys(['tenant', 'currency', 'country', 'theme', 'lang', 'region', 'format', 'section'], 'site');
$cases = [
    'root' => ['root', [], [], '/app/'],
    'default' => ['list', [], [], '/app/news'],
    'identical' => ['list', ['page' => 1], [], '/app/news'],
    'null' => ['list', ['page' => null], [], '/app/news'],
    'changed' => ['list', ['page' => 3], [], '/app/news/3'],
    'overridden' => ['list', ['page' => 3], ['page' => 1], '/app/news'],
    'cast' => ['list', ['page' => 3], ['page' => '1'], '/app/news'],
    'explicit' => ['list', ['page' => 3], ['page' => 2], '/app/news/2'],
    'important' => ['required', [], [], '/app/news/1'],
    'important override' => ['required', ['page' => 9], [], '/app/news/9'],
    'unicode' => ['article', [], [], '/app/caf%C3%A9'],
    'query' => ['filter', [], ['_query' => ['show' => 2]], '/app/news?show=2'],
];

$timings = [];
foreach ($generators as $kind => $generator) {
    foreach ($cases as $case => [$name, $values, $parameters, $expected]) {
        $context->setParameters($values + $shared);
        if ($expected !== $generator->generate($name, $parameters)) {
            throw new RuntimeException('Unexpected URL for '.$case);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $generator->generate($name, $parameters);
        }
        $timings['optional context '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $actual) {
            throw new RuntimeException('Changed URL for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
