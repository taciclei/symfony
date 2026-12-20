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
$routes->add('entry', new Route('/news'));
$context = new RequestContext();
$generators = [
    'regular' => new UrlGenerator($routes, $context),
    'compiled' => new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context),
];
$cases = [
    'plain' => ['news-42', 'news-42'],
    'reserved' => ['?/:@!;,*/%2F', '?/:@!;,*/%2F'],
    'mixed' => ['a b+c&d#e=f%2f', 'a%20b%2Bc%26d%23e%3Df%252f'],
    'unicode' => ['été ☀', '%C3%A9t%C3%A9%20%E2%98%80'],
    'binary' => ["a\0\xff/42", 'a%00%FF/42'],
    'long' => [str_repeat('a/? %2F+', 32), str_repeat('a/?%20%2F%2B', 32)],
];
$timings = [];
foreach ($generators as $kind => $generator) {
    foreach ($cases as $case => [$raw, $encoded]) {
        foreach ([
            'query' => [['q' => $raw], '?q='.$encoded],
            'fragment' => [['_fragment' => $raw], '#'.$encoded],
            'both' => [['q' => $raw, '_fragment' => $raw], '?q='.$encoded.'#'.$encoded],
        ] as $part => [$parameters, $suffix]) {
            $expected = '/news'.$suffix;
            if ($expected !== $generator->generate('entry', $parameters)) {
                throw new RuntimeException('Unexpected URL for '.$case.' '.$part);
            }
            $count = 'long' === $case ? max(2, intdiv($iterations, 4)) : $iterations;
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = $generator->generate('entry', $parameters);
            }
            $timings['encoding '.$kind.' '.$case.' '.$part] = (hrtime(true) - $start) / $count;
            if ($actual !== $expected) {
                throw new RuntimeException('Changed URL.');
            }
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
