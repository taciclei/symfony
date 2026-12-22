<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\BeforeAfterSorter;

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

foreach ([BeforeAfterSorter::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach (['empty', 'single', 'limits', 'pair', 'chain', 'reverse', 'fixed', 'aliases', 'custom', 'branches', 'equal', 'mixed', 'free', 'wide', 'deep', 'large'] as $case) {
    $size = match ($case) {
        'empty' => 0,
        'single' => 1,
        'limits', 'pair' => 2,
        'branches', 'equal', 'mixed', 'free' => 32,
        'wide', 'deep', 'large' => 256,
        default => 4,
    };
    $priorities = $constraints = $aliases = [];
    $plain = in_array($case, ['pair', 'branches', 'wide'], true);
    $before = 'custom' === $case ? 'within' : 'before';
    $after = 'custom' === $case ? 'around' : 'after';
    for ($i = 0; $i < $size; ++$i) {
        $id = 'svc.'.$i;
        $priorities[$id] = match ($case) {
            'limits' => $i ? \PHP_INT_MAX : \PHP_INT_MIN,
            'mixed', 'large' => ($i * 17) % 23 - 11,
            'equal', 'fixed' => 2,
            'reverse' => $i === $size - 1 ? -7 : null,
            default => $i ? null : 7,
        };
        $aliases['alias.'.$i] = [$id];
        if ($i && !in_array($case, ['limits', 'mixed', 'large'], true)) {
            if ('branches' === $case) {
                $constraints['svc.0'][$after][] = $id;
            } elseif (in_array($case, ['aliases', 'custom'], true)) {
                $constraints['svc.'.($i - 1)][$after][] = 'alias.'.$i;
            } else {
                $constraints[$id][$before][] = 'svc.'.($i - 1);
            }
        }
    }

    $seed = array_keys($priorities);
    if ($plain) {
        $expected = 'branches' === $case ? [...array_slice($seed, 1), $seed[0]] : array_reverse($seed);
    } elseif ($constraints) {
        $value = match ($case) {
            'reverse' => -7,
            'equal', 'fixed' => 2,
            default => 7,
        };
        $expected = array_fill_keys(array_reverse($seed), $value);
    } else {
        $expected = $priorities;
        arsort($expected);
    }
    $count = max(10, intdiv($iterations, max(1, intdiv($size, 4))));
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = $plain
                ? BeforeAfterSorter::sort($seed, $constraints)
                : BeforeAfterSorter::sortWithPriorities($priorities, $constraints, $aliases, $before, $after);
        }
        $duration = hrtime(true) - $start;
        if ($expected !== $found) {
            throw new LogicException('Unexpected constraint order for '.$case.'.');
        }
    }
    $results['order '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
