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
$routes->add('one', new Route('/news/{page}', ['page' => 1]));
$routes->add('root', new Route('/{page}', ['page' => null]));
$routes->add('two', new Route('/archive/{year}/{month}', ['year' => '2025', 'month' => 1]));
$routes->add('four', new Route('/browse/{a}/{b}/{c}/{d}', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4]));
$routes->add('six', new Route('/browse/{a}/{b}/{c}/{d}/{e}/{f}', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6]));
$routes->add('important', new Route('/archive/{!page}', ['page' => 1]));
$routes->add('custom', new Route('/items/{id}', ['id' => 1], ['id' => '\d+']));
$routes->add('context', new Route('/article/{slug}', ['slug' => 'home']));
$routes->add('prefix', new Route('/news/{id}/{a}/{b}/{c}', ['a' => 1, 'b' => 2, 'c' => 3]));
$routes->add('required', new Route('/news/{!id}/{a}/{b}', ['id' => 42, 'a' => 1, 'b' => 2]));
$routes->add('empty', new Route('/{a}/{b}', ['a' => null, 'b' => null]));
$routes->add('all', new Route('/news/{a}/{b}/{c}', ['a' => 'a', 'b' => 'b', 'c' => 'c']));
$context = new RequestContext();
$context->setParameter('slug', 'news');
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$cases = [
    'prefix' => ['prefix', ['id' => 'item'], '/news/item'],
    'required' => ['required', [], '/news/42'],
    'empty' => ['empty', [], '/'],
    'mixed' => ['four', ['a' => 8, 'b' => 9], '/browse/8/9'],
    'changed' => ['four', ['d' => 8], '/browse/1/2/3/8'],
    'extra keys' => ['all', ['sort' => 'name'], '/news?sort=name'],
    'encoded' => ['prefix', ['id' => 'café'], '/news/caf%C3%A9'],
    'several' => ['six', ['a' => 8], '/browse/8'],
    'index' => ['index', [], '/news'],
    'one' => ['one', [], '/news'],
    'root' => ['root', [], '/'],
    'two' => ['two', [], '/archive'],
    'four' => ['four', [], '/browse'],
    'six' => ['six', [], '/browse'],
    'important' => ['important', [], '/archive/1'],
    'custom' => ['custom', [], '/items'],
    'context' => ['context', [], '/article/news'],
    'equal' => ['one', ['page' => 1], '/news'],
    'string' => ['one', ['page' => '1'], '/news'],
    'provided' => ['one', ['page' => 3], '/news/3'],
    'partial' => ['two', ['year' => 2026], '/archive/2026'],
    'inner' => ['two', ['month' => 2], '/archive/2025/2'],
    'query' => ['one', ['_query' => ['page' => 2]], '/news?page=2'],
    'extra' => ['one', ['q' => 'news'], '/news?q=news'],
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
        $timings['optional path '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $actual) {
            throw new RuntimeException('Changed URL for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
