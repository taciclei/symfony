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
    'number' => ['\d+', '\d+'],
    'letters' => ['[a-z][a-z0-9._-]{3,48}', '[a-z][a-z0-9._-]{3,48}'],
    'escaped' => ['a\(b\)', 'a\(b\)'],
    'plain' => ['(fr|en)', '(?:fr|en)'],
    'nested' => ['((abc)|(def))-(\d+)', '(?:(?:abc)|(?:def))-(?:\d+)'],
    'named' => ['(?P<item>abc)', '(?:abc)'],
    'angle' => ['(?<code>\d+)', '(?:\d+)'],
    'quote' => ["(?'lang'fr|en)", '(?:fr|en)'],
    'lookaround' => ['(?<!a)(?!draft)[a-z]+', '(?<!a)(?!draft)[a-z]+'],
    'atomic' => ['(?>[a-z]+)(?:-\d+)?', '(?>[a-z]+)(?:-\d+)?'],
    'utf8' => ['(café|thé)-(?<id>\d+)', '(?:café|thé)-(?:\d+)'],
    'many' => [str_repeat('(ab)(?<name>cd)', 12), str_repeat('(?:ab)(?:cd)', 12)],
];

$timings = [];
foreach (['path', 'host'] as $kind) {
    foreach ($cases as $case => [$rule, $expected]) {
        $route = 'host' === $kind
            ? new Route('/news', [], ['id' => $rule], ['utf8' => true], '{id}.example.org')
            : new Route('/news/{id}', [], ['id' => $rule], ['utf8' => true]);
        $compiled = RouteCompiler::compile($route);
        $tokens = 'host' === $kind ? $compiled->getHostTokens() : $compiled->getTokens();
        if ([$expected] !== array_column($tokens, 2)) {
            throw new RuntimeException('Unexpected compiled '.$kind.' for '.$case);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $actual = RouteCompiler::compile($route);
        }
        $timings['capture groups '.$kind.' '.$case] = (hrtime(true) - $start) / $iterations;
        if ($compiled != $actual) {
            throw new RuntimeException('Changed compiled '.$kind.' for '.$case);
        }
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
