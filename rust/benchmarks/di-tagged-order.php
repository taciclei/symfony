<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([ContainerBuilder::class, Definition::class, PriorityTaggedServiceTrait::class, TaggedIteratorArgument::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class TagBenchmark
{
    use PriorityTaggedServiceTrait {
        findAndSortTaggedServices as public resolve;
    }
}

$sorter = new TagBenchmark();
$results = [];
foreach (['empty', 'single', 'pair', 'defaults', 'limits', 'strings', 'exclude', 'constraints', 'typed', 'repeated', 'sorted', 'reverse', 'ties', 'mixed', 'large', 'indexed'] as $case) {
    $size = match ($case) {
        'empty' => 0,
        'single' => 1,
        'pair', 'limits' => 2,
        'sorted', 'reverse', 'ties', 'mixed' => 32,
        'large', 'indexed' => 256,
        default => 4,
    };
    $builder = new ContainerBuilder();
    $keyed = in_array($case, ['typed', 'repeated', 'indexed'], true);
    $tag = $keyed ? new TaggedIteratorArgument('role', 'key') : 'role';
    $exclude = 'exclude' === $case ? ['svc.1', 'svc.3'] : [];
    $rows = [];
    for ($i = 0; $i < $size; ++$i) {
        $id = 'svc.'.$i;
        $definition = $builder->register($id, 'typed' === $case ? stdClass::class : null);
        $priority = match ($case) {
            'sorted' => -$i,
            'reverse', 'pair' => $i,
            'limits' => $i ? \PHP_INT_MAX : \PHP_INT_MIN,
            'strings' => (string) ($i - 2),
            'ties', 'defaults', 'constraints', 'repeated' => 0,
            default => ($i * 17) % 23 - 11,
        };
        foreach ('repeated' === $case ? [0, 1, 2] : [0] as $offset) {
            $key = $id.'.'.$offset;
            $attributes = in_array($case, ['defaults', 'constraints'], true) ? [] : ['priority' => $priority];
            if ($keyed) {
                $attributes['key'] = $key;
            }
            if ('constraints' === $case && 0 === $i) {
                $attributes['after'] = 'svc.3';
            }
            $definition->addTag('role', $attributes);
            if (!in_array($id, $exclude, true)) {
                $rows[] = [$priority, $offset, $key, $id];
            }
        }
    }
    usort($rows, static fn ($a, $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);
    $expected = $keyed ? array_column($rows, 3, 2) : array_column($rows, 3);
    if ('constraints' === $case) {
        $expected = ['svc.3', 'svc.0', 'svc.1', 'svc.2'];
    }
    $count = max(10, intdiv($iterations, max(1, intdiv($size, 4))));
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = $sorter->resolve($tag, $builder, $exclude);
        }
        $duration = hrtime(true) - $start;
        if ($expected !== array_map('strval', $found)) {
            throw new LogicException('Unexpected service order for '.$case.'.');
        }
    }
    $results['iterator '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
