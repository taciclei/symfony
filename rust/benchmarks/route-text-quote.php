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
    'boundary' => str_repeat('r', 63),
    'short' => str_repeat('text', 32),
    'plain' => str_repeat('b', 500),
    'path' => str_repeat('blog/2026/', 65),
    'dots' => str_repeat('news.', 128),
    'dash' => str_repeat('post-', 128),
    'mixed' => str_repeat('pkg.v2+json-', 64),
    'nul' => str_repeat("test\0", 128).'x',
    'binary' => str_repeat("raw.\xff", 128),
    'slashes' => str_repeat('x\\y/', 128),
    'linked' => str_repeat('abc+xyz:', 128),
    'unicode' => str_repeat('café.', 96),
    'pattern' => str_repeat('id[0]+(x)', 64),
    'punctuation' => str_repeat('!#$()*+-.:<=>?[]^|\\', 32),
    'end' => str_repeat('a', 1023).'.',
    'large' => str_repeat('pages/', 512),
];

$timings = [];
foreach ($cases as $case => $text) {
    $utf8 = 'unicode' === $case;
    $route = new Route('/'.$text, options: ['utf8' => $utf8]);
    $expected = '{^'.preg_quote('/'.$text).'$}sD'.($utf8 ? 'u' : '');
    $compiled = RouteCompiler::compile($route);
    if ($expected !== $compiled->getRegex()) {
        throw new RuntimeException(sprintf('Unexpected expression for "%s".', $case));
    }
    $runs = max(1, intdiv($iterations, 1 + intdiv(strlen($text), 256)));
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $actual = RouteCompiler::compile($route);
    }
    $timings['text quote '.$case] = (hrtime(true) - $start) / $runs;
    if ($compiled != $actual) {
        throw new RuntimeException(sprintf('Changed compiled route for "%s".', $case));
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
