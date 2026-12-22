<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\RemoveUnusedDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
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

foreach ([RemoveUnusedDefinitionsPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_connected_definitions')) {
    throw new LogicException('Missing connected definition traversal.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    foreach (['chain', 'fanout', 'cycle', 'alias', 'weak', 'mixed'] as $kind) {
        $builder = new ContainerBuilder();
        $root = $builder->register('root')->setPublic('alias' !== $kind);
        if ('alias' === $kind) {
            $builder->setAlias('public', 'root')->setPublic(true);
        }
        $removed = [];
        $parent = $root;
        for ($i = 0; $i < $size; ++$i) {
            $id = 's.'.$i;
            $service = $builder->register($id);
            $weak = 'weak' === $kind && 0 === $i % 2;
            $reference = new Reference($id, $weak ? ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE : ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE);
            if ($weak) {
                $removed[$id] = $service;
            }
            if ('fanout' === $kind || 'weak' === $kind) {
                $root->addArgument($reference);
            } else {
                $parent->addArgument('mixed' === $kind && 0 === $i ? new ServiceClosureArgument($reference) : $reference);
                $parent = $service;
            }
        }
        if ('cycle' === $kind) {
            $parent->setProperty('first', new Reference('s.0'));
        }

        $pass = new RemoveUnusedDefinitionsPass();
        $pass->process($builder);
        $count = max(8, intdiv(4 * $iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            foreach ($removed as $id => $service) {
                $builder->setDefinition($id, $service);
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['retention '.$kind.' '.$size] = $elapsed / $count;
        if ($size + 2 - count($removed) !== count($builder->getDefinitions()) || ($count + 1) * count($removed) !== count($builder->getCompiler()->getLog())) {
            throw new LogicException('Unexpected retained definitions or removal log.');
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
    $results['retention compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
