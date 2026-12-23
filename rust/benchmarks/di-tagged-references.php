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
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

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

foreach ([PriorityTaggedServiceTrait::class, ContainerBuilder::class, ResolveTaggedIteratorArgumentPass::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_tagged_references')) {
    throw new LogicException('Missing native tagged references.');
}

$results = [];
$pass = new ResolveTaggedIteratorArgumentPass();
foreach ([1, 4, 64, 256] as $size) {
    foreach (['plain', 'priority', 'typed', 'numeric', 'named', 'duplicates'] as $kind) {
        $builder = new ContainerBuilder();
        $indexed = !in_array($kind, ['plain', 'priority'], true);
        $iterator = new TaggedIteratorArgument('work', $indexed ? 'key' : null);
        $rows = [];
        for ($i = 0; $i < $size; ++$i) {
            $id = 'named' === $kind && 0 === $i ? stdClass::class : 'handler.'.$i;
            $priority = 'plain' === $kind ? 0 : ($i * 17) % 13;
            $key = match ($kind) {
                'numeric' => (string) (2 * $i),
                'duplicates' => 'slot.'.($i % 3),
                'named' => "key\0".$i,
                default => 'key.'.$i,
            };
            $builder->register($id, stdClass::class)->addTag('work', ['priority' => $priority, 'key' => $key]);
            $rows[] = [$priority, $key, $id];
        }
        $builder->register('consumer')->addArgument($iterator);
        usort($rows, static fn ($a, $b) => $b[0] <=> $a[0]);
        $expected = [];
        foreach ($rows as [, $key, $id]) {
            if ($indexed) {
                $expected[$key] = new TypedReference($id, stdClass::class, ContainerBuilder::EXCEPTION_ON_INVALID_REFERENCE, $key);
            } else {
                $expected[] = new Reference($id);
            }
        }
        $pass->process($builder);
        $count = max(8, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $pass->process($builder);
        }
        $results['references '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if (serialize($expected) !== serialize($iterator->getValues())) {
            throw new LogicException('Unexpected reference list for '.$kind);
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $count = max(3, intdiv($iterations, 16 * $size));
    $elapsed = 0;
    for ($i = 0; $i < $count; ++$i) {
        $builder = new ContainerBuilder();
        for ($j = 0; $j < $size; ++$j) {
            $builder->register('handler.'.$j, stdClass::class)->addTag('work', ['key' => 'key.'.$j, 'priority' => $j]);
        }
        $builder->register('consumer', IteratorIterator::class)->setPublic(true)->addArgument(new TaggedIteratorArgument('work', 'key'));
        $start = hrtime(true);
        $builder->compile();
        $elapsed += hrtime(true) - $start;
        $services = iterator_to_array($builder->get('consumer'));
        if ($size !== count($services) || 'key.'.($size - 1) !== array_key_first($services) || !$services['key.0'] instanceof stdClass) {
            throw new LogicException('Unexpected compiled iterator.');
        }
    }
    $results['references compile '.$size] = $elapsed / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
