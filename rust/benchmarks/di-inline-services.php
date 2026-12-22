<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\InlineServiceDefinitionsPass;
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

foreach ([InlineServiceDefinitionsPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_inline_service')) {
    throw new LogicException('Missing inline service helper.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    foreach (['public', 'lazy', 'shared', 'cloned', 'multiple', 'weak'] as $kind) {
        $pass = new InlineServiceDefinitionsPass();
        $builder = new ContainerBuilder();
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $consumers = $targets = $refs = [];
        $inline = 'shared' === $kind || 'cloned' === $kind;
        for ($i = 0; $i < $size; ++$i) {
            $id = 'multiple' === $kind ? 'common' : 'target.'.$i;
            $targets[$id] ??= $builder->register($id)->setPublic('public' === $kind)->setLazy('lazy' === $kind)->setShared('cloned' !== $kind);
            $refs[$i] = new Reference($id);
            $consumers[$i] = $builder->register('consumer.'.$i)->setPublic(true)->setArguments([$refs[$i]]);
            $graph->connect('consumer.'.$i, $consumers[$i], $id, $targets[$id], $refs[$i], false, 'weak' === $kind);
        }

        $count = max(8, intdiv(4 * $iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            if ($inline && $i) {
                foreach ($targets as $id => $target) {
                    $builder->setDefinition($id, $target);
                }
                foreach ($consumers as $j => $consumer) {
                    $consumer->setArguments([$refs[$j]]);
                }
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['inline '.$kind.' '.$size] = $elapsed / $count;
        foreach ($consumers as $i => $consumer) {
            $item = $consumer->getArgument(0);
            if ($inline !== ($item instanceof Definition)
                || $inline === $builder->hasDefinition((string) $refs[$i])
                || (!$inline && $item !== $refs[$i])
                || ($inline && ('shared' === $kind) !== ($item === $targets[(string) $refs[$i]]))
            ) {
                throw new LogicException('Unexpected service identity.');
            }
        }
        if (($inline ? $size * $count : 0) !== count($builder->getCompiler()->getLog())) {
            throw new LogicException('Unexpected inline log count.');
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
    $results['inline compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
