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

$paths = static fn (int $n, string $parent = '/') => array_map(static fn (int $i) => $parent.chr(65 + $i).'/news', range(0, $n - 1));
$wide = $paths(16);
$cases = [
    'short' => $paths(5),
    'eight' => $paths(8),
    'wide' => $wide,
    'alphabet' => $paths(26),
    'first' => [...$wide, '/A/news/one'],
    'middle' => [...$wide, '/H/news/two'],
    'last' => [...$wide, '/P/news/three'],
    'parent' => [...$wide, '/', '/H/news/more'],
    'dynamic' => [...$wide, '/(.*)', '/A/news/show'],
    'barrier' => ['/A/x', '/(.*)', ...array_slice($wide, 1), '/A/y'],
    'group' => ['/(ab)/a', ...$wide, '/(ab)/b'],
    'class' => ['/([^/]++)/a', ...$wide, '/([^/]++)/b'],
    'bytes' => ["/x\0a", ...$wide, "/x\0b"],
    'utf8' => ['/café', ...$wide, '/cafè'],
    'escape' => ['/a\.html', ...$wide, '/a\+json'],
    'nested' => $paths(16, '/api/v1/'),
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
    $timings['prefix order '.$case] = (hrtime(true) - $start) / $runs;
    if ($expected != $tree) {
        throw new RuntimeException('Changed grouping for '.$case);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
