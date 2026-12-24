<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedClassMapArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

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

foreach ([ResolveTaggedClassMapArgumentPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_tagged_class_map')) {
    throw new LogicException('Missing tagged class map helper.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    foreach (['plain', 'nested', 'first', 'last', 'mixed', 'dense'] as $kind) {
        $pass = new ResolveTaggedClassMapArgumentPass();
        $builder = new ContainerBuilder();
        $builder->register('source', ArrayObject::class)->addResourceTag('work', ['key' => 'a']);
        $builder->register('priority', stdClass::class)->addResourceTag('work', ['key' => 'b', 'priority' => 7]);
        $pending = [];
        for ($i = 0; $i < $size; ++$i) {
            $definition = $builder->register('consumer.'.$i);
            $tagged = match ($kind) {
                'first' => 0 === $i,
                'last' => $size === $i + 1,
                'mixed' => 0 === $i % 8,
                'dense' => true,
                default => false,
            };
            if ($tagged) {
                $definition->addArgument($pending[] = new TaggedClassMapArgument('work', 'key'));
            } elseif ('nested' === $kind || 'mixed' === $kind) {
                $definition->setProperties(['service' => new Definition(null, [[new Reference('source')]])]);
                $definition->addMethodCall('setPriority', [new Reference('priority')]);
            }
        }
        $count = max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($pending as $map) {
                $map->setValues([]);
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['class map '.$kind.' '.$size] = $elapsed / $count;
        foreach ($pending as $map) {
            if (['b' => stdClass::class, 'a' => ArrayObject::class] !== $map->getValues()) {
                throw new LogicException('Unexpected class map contents.');
            }
        }
    }
    foreach (['ordered', 'duplicates'] as $kind) {
        $builder = new ContainerBuilder();
        $map = new TaggedClassMapArgument('list', 'key');
        $pass = new ResolveTaggedClassMapArgumentPass();
        $builder->register('reader')->addArgument($map);
        $keys = 'ordered' === $kind ? $size : intdiv($size, 2);
        $expected = [];
        for ($i = 0; $i < $size; ++$i) {
            $builder->register('source.'.$i, 'Source'.$i)->addResourceTag('list', [
                'key' => 'k'.($i % $keys),
                'priority' => 'ordered' === $kind ? 0 : $i,
            ]);
            $source = 'ordered' === $kind ? $i : $size - 1 - $i;
            $expected['k'.($source % $keys)] ??= 'Source'.$source;
        }
        $count = max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            $map->setValues([]);
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['class map '.$kind.' '.$size] = $elapsed / $count;
        if ($expected !== $map->getValues()) {
            throw new LogicException('Unexpected duplicate or priority order.');
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $count = max(3, intdiv($iterations, 16 * $size));
    $elapsed = 0;
    for ($i = 0; $i < $count; ++$i) {
        $builder = new ContainerBuilder();
        $builder->register('source', ArrayIterator::class)->setPublic(true);
        for ($j = 0; $j < $size; ++$j) {
            $builder->register('consumer.'.$j, IteratorIterator::class)->setArguments([new Reference('source')])->setPublic(true);
        }
        $start = hrtime(true);
        $builder->compile();
        $elapsed += hrtime(true) - $start;
        if (!$builder->get('consumer.'.($size - 1)) instanceof IteratorIterator) {
            throw new LogicException('Missing compiled consumer.');
        }
    }
    $results['class map compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
