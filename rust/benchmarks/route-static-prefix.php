<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCompiler;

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

foreach ([Route::class, RouteCompiler::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$cases = [
    'literal' => ['/news', [], '/news'],
    'variable' => ['/{id}', [], ''],
    'optional' => ['/{id}', ['id' => null], ''],
    'important' => ['/{!id}', ['id' => '0'], ''],
    'slash' => ['/news/{id}', [], '/news'],
    'dot' => ['/news.{format}', [], '/news.'],
    'default' => ['/news.{format}', ['format' => null], '/news'],
    'dash' => ['/news-{tag}', [], '/news-'],
    'space' => ['/news {tag}', [], '/news '],
    'adjacent' => ['/news{id}', [], '/news'],
    'followed' => ['/news.{id}/{page}', ['page' => null], '/news.'],
    'lang' => ['/{lang}/news.{id}', ['lang' => 'en'], ''],
    'multi' => ['/news_{id}-{slug}', [], '/news_'],
    'unicode' => ['/café-{tag}', [], '/café-'],
    'binary' => ["/a\0-{tag}", [], "/a\0-"],
    'long' => ['/'.str_repeat('x', 500).'-{tag}', [], '/'.str_repeat('x', 500).'-'],
];

$timings = [];
foreach ($cases as $case => [$path, $defaults, $expected]) {
    $route = new Route($path, $defaults, [], ['utf8' => true]);
    $compiled = RouteCompiler::compile($route);
    if ($expected !== $compiled->getStaticPrefix()) {
        throw new RuntimeException('Unexpected static prefix for '.$case);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = RouteCompiler::compile($route);
    }
    $timings['static prefix '.$case] = (hrtime(true) - $start) / $iterations;
    if ($compiled != $actual) {
        throw new RuntimeException('Changed compiled route for '.$case);
    }
}
echo json_encode($timings, \JSON_THROW_ON_ERROR);
