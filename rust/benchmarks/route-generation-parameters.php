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
$routes->add('post', new Route('/news/{id}'));
$routes->add('archive', new Route('/news/{year}/{month}'));
$routes->add('optional', new Route('/news/{year}/{month}', ['month' => 1]));
$routes->add('host', new Route('/news/{id}', host: '{tenant}.example.test'));
$routes->add('locale', new Route('/{_locale}/news/{id}', ['_locale' => 'en', '_controller' => 'show']));
$routes->add('four', new Route('/{a}/{b}/{c}/{d}'));
$routes->add('eight', new Route('/{a}/{b}/{c}/{d}/{e}/{f}/{g}/{h}'));
$routes->add('nine', new Route('/{a}/{b}/{c}/{d}/{e}/{f}/{g}/{h}/{i}'));
$context = new RequestContext();
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$four = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4];
$eight = $four + ['e' => 5, 'f' => 6, 'g' => 7, 'h' => 8];
$cases = [
    'fixed' => ['index', [], [], '/news'],
    'fixed query' => ['index', ['page' => 2], [], '/news?page=2'],
    'one' => ['post', ['id' => 123], [], '/news/123'],
    'context' => ['post', [], ['id' => '42'], '/news/42'],
    'override' => ['post', ['id' => '42'], ['id' => '123'], '/news/42'],
    'two' => ['archive', ['year' => '2026', 'month' => 9], [], '/news/2026/9'],
    'reverse' => ['archive', ['month' => 9, 'year' => 2026], [], '/news/2026/9'],
    'default' => ['optional', ['year' => 2026, 'month' => 1], [], '/news/2026'],
    'partial' => ['optional', ['year' => 2026], [], '/news/2026'],
    'host' => ['host', ['id' => 42, 'tenant' => 'shop'], [], '//shop.example.test/news/42'],
    'locale' => ['locale', ['id' => 123, '_locale' => 'fr'], [], '/fr/news/123'],
    'four' => ['four', $four, [], '/1/2/3/4'],
    'eight' => ['eight', array_reverse($eight), [], '/1/2/3/4/5/6/7/8'],
    'nine' => ['nine', $eight + ['i' => 9], [], '/1/2/3/4/5/6/7/8/9'],
    'extra' => ['post', ['id' => 5, 'q' => 'a b'], [], '/news/5?q=a%20b'],
    'query' => ['post', ['id' => 5, '_query' => ['q' => 'a b']], [], '/news/5?q=a%20b'],
];

$timings = [];
foreach ($generators as $kind => $generator) {
    foreach ($cases as $case => [$name, $parameters, $values, $expected]) {
        $context->setParameters($values);
        if ($expected !== $generator->generate($name, $parameters)) {
            throw new RuntimeException('Unexpected URL for '.$case);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $generator->generate($name, $parameters);
        }
        $timings['parameters '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $actual) {
            throw new RuntimeException('Changed URL for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
