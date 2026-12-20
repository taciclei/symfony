<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Matcher\Dumper\StaticPrefixCollection;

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

if (!str_starts_with((new ReflectionClass(StaticPrefixCollection::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected routing source.');
}

$cases = [
    'one' => ['/news'],
    'siblings' => ['/blog/one', '/blog/two'],
    'unrelated' => ['/api', '/blog', '/catalog'],
    'long' => ['/'.str_repeat('x', 500).'a', '/'.str_repeat('x', 500).'b'],
    'nested' => ['/cat/foo', '/cat/bar', '/cat/baz'],
    'escape' => ['/a\.html', '/a\+json'],
    'incomplete' => ['/x(ab', '/x(ac'],
    'utf8' => ['/café', '/cafè'],
    'bytes' => ["/a\0b", "/a\0c"],
    'group' => ['/x([^/]++)/a', '/x([^/]++)/b'],
    'optional' => ['/x([^/]++)?/a', '/x([^/]++)/b'],
    'fixed' => ['/x(ab)/a', '/x(ab)/b'],
    'variable' => ['/x(a+)/a', '/x(a+)/b'],
    'order' => ['/a/1', '/a/2', '/(.*)', '/a/3'],
    'wide' => array_map(static fn (int $i) => '/'.chr(65 + $i).'/news', range(0, 15)),
    'deep' => array_map(static fn (int $i) => '/'.str_repeat('a', $i).'b', range(1, 16)),
];

$timings = [];
foreach ($cases as $case => $prefixes) {
    $expected = new StaticPrefixCollection();
    foreach ($prefixes as $name => $prefix) {
        $expected->addRoute($prefix, [$name]);
    }
    $runs = max(1, intdiv($iterations, count($prefixes)));
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $tree = new StaticPrefixCollection();
        foreach ($prefixes as $name => $prefix) {
            $tree->addRoute($prefix, [$name]);
        }
    }
    $timings['common prefix '.$case] = (hrtime(true) - $start) / $runs;
    if ($expected != $tree) {
        throw new RuntimeException('Changed grouping for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
