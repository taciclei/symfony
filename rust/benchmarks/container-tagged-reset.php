<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ServicesResetter;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([ServicesResetter::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class TaggedCounter
{
    public int $calls = 0;
    public int $flags = 0;

    public function reset(bool $shutdown = false): void
    {
        if ($shutdown) {
            ++$this->flags;
        }
        ++$this->calls;
    }
}

$plain = ['reset', false, null];
$flag = ['reset', false, 'flag'];
$only = ['reset', false, 'only'];
$optional = ['reset', true, null];
$missing = ['unavailable', true, 'flag'];
$cases = [
    'string' => [['reset'], 1, 0, 0],
    'tuple' => [[$plain], 1, 0, 0],
    'flag' => [[$flag], 1, 0, 1],
    'only' => [[$only], 0, 1, 0],
    'optional' => [[$optional], 1, 0, 0],
    'missing' => [[$missing], 0, 0, 0],
    'legacy' => [[['reset' => 'flag'], ['?missing' => null]], 1, 0, 1],
    'lazy' => [[$plain], 0, 0, 0],
    'tracked' => [[$flag, $only], 1, 1, 1],
    'mixed' => [[$flag, $only, 'reset', '?missing', $missing, $optional, $plain], 4, 1, 1],
    'repeated' => [array_fill(0, 16, $flag), 16, 0, 16],
    'batch' => [[$plain, $only, $flag], 2, 1, 1],
];
$results = [];
foreach ($cases as $case => [$methods, $regular, $extra, $flags]) {
    foreach ([false, true] as $shutdown) {
        $counter = new TaggedCounter();
        $count = 'batch' === $case ? 16 : 1;
        $map = null;
        if ('tracked' === $case) {
            $map = new WeakMap();
            $map[$counter] = $methods;
            $services = $tags = [];
        } else {
            $service = 'lazy' === $case ? (new ReflectionClass(TaggedCounter::class))->newLazyGhost(static function () {
                throw new LogicException('Unexpected initialization.');
            }) : $counter;
            $services = array_fill(0, $count, $service);
            $tags = array_fill(0, $count, $methods);
        }
        $resetter = new ServicesResetter(new ArrayIterator($services), $tags, $map);
        for ($i = -100; $i < $iterations; ++$i) {
            if (0 === $i) {
                $start = hrtime(true);
            }
            if ($shutdown) {
                // Shutdown clears the resetter. Keep the next iteration independent.
                (clone $resetter)->reset(true);
            } else {
                $resetter->reset();
            }
        }
        $results[$case.($shutdown ? ' stop' : '')] = (hrtime(true) - $start) / $iterations;
        $visits = $count * ($iterations + 100);
        if ($counter->calls !== $visits * ($regular + ($shutdown ? $extra : 0)) || $counter->flags !== $visits * ($shutdown ? $flags : 0)) {
            throw new LogicException('Unexpected invocation count for '.$case);
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
