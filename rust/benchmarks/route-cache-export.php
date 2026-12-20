<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;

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

if (!str_starts_with((new ReflectionClass(CompiledUrlMatcherDumper::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected routing source.');
}

$route = [['_route' => 'edit', '_controller' => 'Item::edit'], ['id'], ['GET' => 0], null, false, false, null];
$cases = [
    'path' => '/news/edited',
    'name' => 'catalogue_fr',
    'regex' => '{^/blog/(?P<slug>[^/]++)/(?P<id>\d+)$}sD',
    'multibyte' => "/café/東京\n🌍",
    'binary' => "a\0b\xff\\\n'",
    'integer' => -2147483648,
    'flag' => true,
    'long' => str_repeat('/path', 256),
    'ids' => range(1, 24),
    'sequential' => ['a', 'b', 'c'],
    'sparse' => [0 => 'abc', 3 => 'def', 4 => false, -1 => 'end'],
    'defaults' => ['_route' => 'news', '_controller' => 'News::show', 'id' => null],
    'entry' => $route,
    'matcher' => array_fill(0, 16, $route),
    'generator' => [['id'], ['page' => 1], ['id' => '\d+'], [['variable', '/', '[^/]++', 'id'], ['text', '/news']], [], []],
    'aliases' => array_combine(range('A', 'Z'), array_fill(0, 26, ['route.fr', null])),
];

$timings = [];
foreach ($cases as $case => $value) {
    $expected = CompiledUrlMatcherDumper::export($value);
    $runs = max(1, intdiv($iterations, is_array($value) ? count($value) : 1));
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $actual = CompiledUrlMatcherDumper::export($value);
    }
    $timings['cache export '.$case] = (hrtime(true) - $start) / $runs;
    if ($expected !== $actual) {
        throw new RuntimeException('Changed cache bytes for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
