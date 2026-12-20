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
$routes->add('basic', new Route('/news/{id}'));
$routes->add('number', new Route('/news/{id}', [], ['id' => '\d+']));
$routes->add('look', new Route('/news/{id}', [], ['id' => '(?!draft)[a-z]+']));
$routes->add('letters', new Route('/news/{id}', [], ['id' => '[a-z]{2,12}']));
$routes->add('unicode', new Route('/news/{id}', [], ['id' => '\p{L}+'], ['utf8' => true]));
$routes->add('path', new Route('/news/{id}', [], ['id' => '.+']));
$routes->add('many', new Route('/news/{lang}/{section}/{id}/{page}', [], ['lang' => 'en|fr', 'id' => '\d+', 'page' => '\d+']));
$routes->add('suffix', new Route('/news/{id}.{format}', ['format' => 'html']));
$routes->add('host', new Route('/news/{id}', [], ['lang' => 'en|fr'], [], '{lang}.example.org'));
$context = new RequestContext();
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$cases = [
    'slug' => ['basic', ['id' => 'article'], '/news/article'],
    'number' => ['number', ['id' => 42], '/news/42'],
    'string' => ['number', ['id' => '42'], '/news/42'],
    'lookaround' => ['look', ['id' => 'article'], '/news/article'],
    'letters' => ['letters', ['id' => 'article'], '/news/article'],
    'utf8' => ['unicode', ['id' => 'café'], '/news/caf%C3%A9'],
    'spaces' => ['basic', ['id' => 'café noir'], '/news/caf%C3%A9%20noir'],
    'slash' => ['path', ['id' => 'a/b'], '/news/a/b'],
    'escaped' => ['path', ['id' => 'a%2Fb'], '/news/a%2Fb'],
    'dot' => ['basic', ['id' => 'a.txt'], '/news/a.txt'],
    'several' => ['many', ['lang' => 'fr', 'section' => 'actu', 'id' => 1, 'page' => 22], '/news/fr/actu/1/22'],
    'suffix' => ['suffix', ['id' => 'item', 'format' => 'json'], '/news/item.json'],
    'optional' => ['suffix', ['id' => 'item'], '/news/item'],
    'host' => ['host', ['lang' => 'fr', 'id' => 'item'], '//fr.example.org/news/item'],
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
        $timings['emitted path '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $actual) {
            throw new RuntimeException('Changed URL for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
