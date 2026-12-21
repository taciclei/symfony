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
$routes->add('secure', new Route('/news', schemes: ['https']));
$routes->add('blog', new Route('/news', host: 'blog.test'));
$routes->add('shop', new Route('/news', host: '{tenant}.example.test'));
$context = new RequestContext('/app');
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$cases = [
    'http' => ['index', [], 'http', 'example.test', 80, 443, 0, 'http://example.test/app/news'],
    'https' => ['index', [], 'https', 'example.test', 80, 443, 0, 'https://example.test/app/news'],
    'port' => ['index', [], 'http', 'example.test', 8080, 443, 0, 'http://example.test:8080/app/news'],
    'secure' => ['index', [], 'https', 'example.test', 80, 8443, 0, 'https://example.test:8443/app/news'],
    'ipv6' => ['post', ['id' => 42], 'https', '[::1]', 80, 9443, 0, 'https://[::1]:9443/app/news/42'],
    'network' => ['index', [], 'http', 'example.test', 80, 443, 3, '//example.test/app/news'],
    'network port' => ['index', [], 'https', 'example.test', 80, 8443, 3, '//example.test:8443/app/news'],
    'custom' => ['index', [], 'file', '', 8080, 8443, 0, 'file:///app/news'],
    'no scheme' => ['index', [], '', 'example.test', 80, 443, 0, '//example.test/app/news'],
    'no host' => ['index', [], 'http', '', 8080, 443, 0, '/app/news'],
    'required' => ['secure', [], 'http', 'example.test', 8080, 8443, 1, 'https://example.test:8443/app/news'],
    'blog' => ['blog', [], 'http', 'example.test', 8080, 443, 1, '//blog.test:8080/app/news'],
    'tenant' => ['shop', ['tenant' => 'store'], 'https', 'example.test', 80, 8443, 1, '//store.example.test:8443/app/news'],
    'query' => ['index', ['page' => 2], 'https', 'example.test', 80, 443, 0, 'https://example.test/app/news?page=2'],
    'fragment' => ['index', ['_fragment' => 'a b'], 'https', 'example.test', 80, 443, 0, 'https://example.test/app/news#a%20b'],
    'plain' => ['index', [], 'http', 'example.test', 8080, 443, 1, '/app/news'],
];

$timings = [];
foreach ($generators as $kind => $generator) {
    foreach ($cases as $case => [$name, $parameters, $scheme, $host, $http, $https, $type, $expected]) {
        $context->setScheme($scheme)->setHost($host)->setHttpPort($http)->setHttpsPort($https);
        if ($expected !== $generator->generate($name, $parameters, $type)) {
            throw new RuntimeException('Unexpected URL for '.$case);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = $generator->generate($name, $parameters, $type);
        }
        $timings['authority '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($expected !== $actual) {
            throw new RuntimeException('Changed URL for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
