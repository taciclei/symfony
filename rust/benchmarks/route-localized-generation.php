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

$timings = [];
foreach ([1, 16, 512] as $width) {
    $routes = new RouteCollection();
    for ($i = 0; $i < $width; ++$i) {
        $routes->add('entry'.$i, new Route('/news/'.$i));
        $routes->add('entry'.$i.'.fr', new Route('/actualites/'.$i, ['_canonical_route' => 'entry'.$i, '_locale' => 'fr']));
        $routes->add('entry'.$i.'.fr_CA', new Route('/ca/'.$i, ['_canonical_route' => 'entry'.$i, '_locale' => 'fr_CA']));
        $routes->add('portugal'.$i, new Route('/pt/'.$i, ['_canonical_route' => 'portugal'.$i, '_locale' => 'pt']));
        $routes->addAlias('entry'.$i.'.pt', 'portugal'.$i);
        $routes->add('entry'.$i.'.es', new Route('/other/'.$i, ['_canonical_route' => 'other', '_locale' => 'es']));
    }
    $context = new RequestContext();
    $dumper = new CompiledUrlGeneratorDumper($routes);
    $generators = [
        'regular' => new UrlGenerator($routes, $context),
        'compiled' => new CompiledUrlGenerator($dumper->getCompiledRoutes() + $dumper->getCompiledAliases(), $context),
    ];
    $index = $width - 1;
    $name = 'entry'.$index;
    foreach ($generators as $kind => $generator) {
        foreach ([
            'base' => [null, '/news/'],
            'exact' => ['fr', '/actualites/'],
            'regional' => ['fr_CA', '/ca/'],
            'parent' => ['fr_FR', '/actualites/'],
            'multi' => ['fr_CA_extra', '/actualites/'],
            'missing' => ['de', '/news/'],
            'fallback' => ['en_US', '/news/'],
            'other' => ['es', '/news/'],
            'alias' => ['pt', '/pt/'],
            'alias parent' => ['pt_BR', '/pt/'],
        ] as $case => [$locale, $path]) {
            $context->setParameter('_locale', $locale);
            $expected = $path.$index;
            if ($expected !== $generator->generate($name)) {
                throw new RuntimeException('Unexpected localized route for '.$case);
            }
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $actual = $generator->generate($name);
            }
            $timings['localized '.$kind.' '.$case.' '.$width] = (hrtime(true) - $start) / $iterations;
            if ($actual !== $expected) {
                throw new RuntimeException('Changed URL.');
            }
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
