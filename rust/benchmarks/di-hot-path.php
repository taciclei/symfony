<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ResolveHotPathPass;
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

foreach ([ResolveHotPathPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_hot_path')) {
    throw new LogicException('Missing hot path helper.');
}

$results = [];
$tag = 'container.hot_path';
foreach ([4, 64, 512] as $size) {
    foreach (['plain', 'chain', 'reverse', 'cycle', 'weak', 'mixed'] as $kind) {
        $pass = new ResolveHotPathPass();
        $builder = new ContainerBuilder();
        $definitions = [];
        for ($i = 0; $i < $size; ++$i) {
            $definition = $definitions[] = $builder->register('consumer.'.$i);
            $next = 'reverse' === $kind ? $i - 1 : ($i + 1) % $size;
            if ('reverse' === $kind ? 0 === $i : (0 === $next && 'cycle' !== $kind)) {
                continue;
            }
            $reference = new Reference('consumer.'.$next, 'weak' === $kind ? ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE : ContainerBuilder::EXCEPTION_ON_INVALID_REFERENCE);
            if ('mixed' === $kind && 0 === $i % 2) {
                $definition->setProperties(['child' => new Definition(null, [$reference])]);
            } elseif ('mixed' === $kind) {
                $definition->addMethodCall('setNext', [$reference]);
            } else {
                $definition->addArgument($reference);
            }
        }
        $count = max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($definitions as $definition) {
                $definition->clearTag($tag);
            }
            if ('plain' !== $kind) {
                $definitions['reverse' === $kind ? $size - 1 : 0]->addTag($tag);
            }

            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['hot '.$kind.' '.$size] = $elapsed / $count;
        foreach ($definitions as $i => $definition) {
            $expected = 'plain' !== $kind && ('weak' !== $kind || 0 === $i);
            if (($expected ? [[]] : []) !== $definition->getTag($tag)) {
                throw new LogicException('Unexpected propagated tag.');
            }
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
    $results['hot compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
