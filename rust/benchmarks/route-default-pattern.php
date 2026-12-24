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
    'last' => ['', '[^/]++', '[^\.]++'],
    'literal' => ['end', '[^/]+', '[^\.]+'],
    'slash' => ['/text', '[^/]++', '[^\./]++'],
    'dot' => ['.json', '[^/\.]++', '[^\.]++'],
    'dash' => ['-{page}', '[^/\-]++', '[^\.\-]++'],
    'tilde' => ['~{page}', '[^/~]++', '[^\.~]++'],
    'optional' => ['.{format}', '[^/\.]++', '[^\.]++'],
    'adjacent' => ['{page}', '[^/]+', '[^\.]+'],
    'important' => ['{!page}.{format}', '[^/]+', '[^\.]+'],
    'following' => ['{page}.{format}', '[^/\.]+', '[^\.]+'],
    'several' => ['{page}{part}-{format}', '[^/\-]+', '[^\.\-]+'],
    'unicode' => ['é{page}', '[^/]+', '[^\.]+'],
    'multiple' => ['-{page}/{section}.{format}', '[^/\-]++', '[^\.\-]++'],
    'long' => [str_repeat('a', 256).'.{format}', '[^/]+', '[^\.]+'],
];

$timings = [];
foreach (['path', 'host'] as $kind) {
    foreach ($cases as $case => [$suffix, $path, $host]) {
        $defaults = 'optional' === $case ? ['format' => 'html'] : [];
        $route = 'host' === $kind
            ? new Route('/news', $defaults, [], ['utf8' => true], '{id}'.$suffix)
            : new Route('/news/{id}'.$suffix, $defaults, [], ['utf8' => true]);
        $compiled = RouteCompiler::compile($route);
        $tokens = 'host' === $kind ? $compiled->getHostTokens() : $compiled->getTokens();
        if (('host' === $kind ? $host : $path) !== array_column($tokens, 2, 3)['id']) {
            throw new RuntimeException('Unexpected default requirement in '.$kind.' for '.$case);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = RouteCompiler::compile($route);
        }
        $timings['default pattern '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($compiled != $actual) {
            throw new RuntimeException('Changed compiled '.$kind.' for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
