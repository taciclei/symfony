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

$cases = [
    'boundary' => str_repeat('r', 64),
    'local' => str_repeat('/a', 62),
    'spill' => str_repeat('r', 127),
    'page' => str_repeat('/page', 51),
    'controller' => 'App\\'.str_repeat('Blog', 80).'::show',
    'joined' => str_repeat('fr/', 128)."'".str_repeat('en/', 128),
    'early' => "\0".str_repeat('a', 1023),
    'late' => str_repeat('a', 1023)."\n",
    'binary' => str_repeat("\xff\r", 320),
    'multibyte' => str_repeat('été', 140),
    'line' => str_repeat('a', 63)."\n'".str_repeat('b', 511),
    'path' => str_repeat('/news/{id}', 128),
    'regex' => str_repeat('[a-z0-9._~/-]{1,64}', 64),
    'defaults' => str_repeat('/section', 256),
    'localized' => str_repeat('/fr/produits/{slug}', 160),
    'large' => str_repeat('/foo', 1024),
];

$timings = [];
foreach ($cases as $case => $value) {
    $expected = str_replace("\n", '\'."\n".\'', var_export($value, true));
    if ($expected !== CompiledUrlMatcherDumper::export($value)) {
        throw new RuntimeException('Unexpected literal for '.$case.'.');
    }
    $runs = max(1, intdiv($iterations, 1 + intdiv(strlen($value), 256)));
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $actual = CompiledUrlMatcherDumper::export($value);
    }
    $timings['cache string '.$case] = (hrtime(true) - $start) / $runs;
    if ($expected !== $actual) {
        throw new RuntimeException('Changed cache bytes for '.$case.'.');
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
