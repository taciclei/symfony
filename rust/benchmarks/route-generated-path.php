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
$routes->add('entry', new Route('/news/{value}', requirements: ['value' => '.+']));
$routes->add('index', new Route('/news'));
$routes->add('dots', new Route('/news/./../a//./..'));
$routes->add('mixed', new Route('/news/.. /.././#?+/@ê/..', options: ['utf8' => true]));
$context = new RequestContext();
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$cases = [
    'static' => [null, ''],
    'plain' => ['news-42', '/news-42'],
    'literal' => ['a~@b:c;d,e=f+g!h*i|j', '/a~@b:c;d,e=f+g!h*i|j'],
    'reserved' => ['a /?#', '/a%20/%3F%23'],
    'escaped' => ['%2F/%2f/%252F', '/%2F/%252f/%25252F'],
    'bytes' => ["café\0\xff", '/caf%C3%A9%00%FF'],
    'hidden' => ['.well-known/.../..x', '/.well-known/.../..x'],
    'dots' => [null, '/%2E/%2E%2E/a//%2E/%2E%2E'],
    'mixed' => [null, '/..%20/%2E%2E/%2E/%23%3F+/@%C3%AA/%2E%2E'],
    'long' => [str_repeat('aB/x../#%2F +', 40), '/'.str_repeat('aB/x../%23%2F%20+', 40)],
];
$timings = [];
foreach ($generators as $kind => $generator) {
    foreach ($cases as $case => [$raw, $suffix]) {
        $route = null === $raw ? ('static' === $case ? 'index' : $case) : 'entry';
        $parameters = null === $raw ? [] : ['value' => $raw];
        $expected = '/news'.$suffix;
        if ($expected !== $generator->generate($route, $parameters)) {
            throw new RuntimeException('Unexpected URL for '.$case);
        }
        $count = 'long' === $case ? max(2, intdiv($iterations, 4)) : $iterations;
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $generator->generate($route, $parameters);
        }
        $timings['generated path '.$kind.' '.$case] = (hrtime(true) - $start) / $count;
        if ($actual !== $expected) {
            throw new RuntimeException('Changed URL.');
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
