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
    'literal' => [new Route('/news.html'), '{^/news\.html$}sD'],
    'symbols' => [new Route('/a+#b&c'), '{^/a\+\#b&c$}sD'],
    'long' => [new Route('/'.str_repeat('news.', 128)), '{^/'.str_repeat('news\.', 128).'$}sD'],
    'bytes' => [new Route("/a\0\xff"), "{^/a\\000\xff$}sD"],
    'required' => [new Route('/{id}', [], ['id' => '\d+']), '{^/(?P<id>\d+)$}sD'],
    'optional' => [new Route('/{id}', ['id' => null]), '{^/(?P<id>[^/]++)?$}sD'],
    'important' => [new Route('/{!id}', ['id' => null]), '{^/(?P<id>[^/]++)$}sD'],
    'trailing' => [new Route('/news/{id}', ['id' => null]), '{^/news(?:/(?P<id>[^/]++))?$}sD'],
    'nested' => [new Route('/news/{year}/{month}', ['year' => '2026', 'month' => '01']), '{^/news(?:/(?P<year>[^/]++)(?:/(?P<month>[^/]++))?)?$}sD'],
    'leading' => [new Route('/{year}/{month}', ['year' => '2026', 'month' => '01']), '{^/(?P<year>[^/]++)?(?:/(?P<month>[^/]++))?$}sD'],
    'format' => [new Route('/{page}.{format}', ['format' => 'html']), '{^/(?P<page>[^/\.]++)(?:\.(?P<format>[^/]++))?$}sD'],
    'alternate' => [new Route('/{lang}/{id}', [], ['lang' => '(en|fr)', 'id' => '\d{1,8}']), '{^/(?P<lang>(?:en|fr))/(?P<id>\d{1,8})$}sD'],
    'unicode' => [new Route('/café/{slug}', [], ['slug' => '\p{L}+'], ['utf8' => true]), '{^/café/(?P<slug>\p{L}+)$}sDu'],
    'host' => [new Route('/news', [], [], [], '{lang}.example.org'), '{^/news$}sD', '{^(?P<lang>[^\.]++)\.example\.org$}sDi'],
    'domain' => [new Route('/news', [], [], [], 'example.org'), '{^/news$}sD', '{^example\.org$}sDi'],
    'both' => [new Route('/café/{slug}', [], ['slug' => '\p{L}+', 'tenant' => '[a-z]+'], ['utf8' => true], '{tenant}.example.org'), '{^/café/(?P<slug>\p{L}+)$}sDu', '{^(?P<tenant>[a-z]+)\.example\.org$}sDiu'],
];

$timings = [];
foreach ($cases as $case => $data) {
    [$route, $expected] = $data;
    $compiled = RouteCompiler::compile($route);
    if ($expected !== $compiled->getRegex() || ($data[2] ?? null) !== $compiled->getHostRegex()) {
        throw new RuntimeException('Unexpected compiled expression for '.$case);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = RouteCompiler::compile($route);
    }
    $timings['compiled pattern '.$case] = (hrtime(true) - $start) / $iterations;
    if ($compiled != $actual) {
        throw new RuntimeException('Changed compiled expression for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
