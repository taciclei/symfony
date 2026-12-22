<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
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

foreach ([AnalyzeServiceReferencesPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_reference_analysis')) {
    throw new LogicException('Missing reference graph traversal.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    foreach (['empty', 'direct', 'alias', 'iterator', 'wither', 'nested'] as $kind) {
        $builder = new ContainerBuilder();
        $builder->register('target', stdClass::class);
        if ('alias' === $kind) {
            $builder->setAlias('one', 'target');
            $builder->setAlias('two', 'one');
        }
        for ($i = 0; $i < $size; ++$i) {
            $definition = $builder->register('consumer.'.$i, stdClass::class);
            $ref = new Reference('alias' === $kind ? 'two' : 'target');
            match ($kind) {
                'empty' => $definition->setArguments([1, true, 'text']),
                'iterator' => $definition->setArguments([new IteratorArgument([$ref, $ref])]),
                'wither' => $definition->setProperty('p', $ref)->addMethodCall('with', [$ref], true)->addMethodCall('set', [$ref]),
                'nested' => $definition->setArguments([new Definition(stdClass::class, [['key' => $ref]])]),
                default => $definition->setArguments([$ref]),
            };
        }
        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $count = max(8, intdiv(4 * $iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $pass->process($builder);
        }
        $results['analysis '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $expected = match ($kind) {
            'empty' => 0,
            'alias' => $size + 2,
            'iterator' => 2 * $size,
            'wither' => 3 * $size,
            default => $size,
        };
        $actual = $graph->hasNode('target') ? count($graph->getNode('target')->getInEdges()) : 0;
        if ($actual !== $expected) {
            throw new LogicException('Unexpected number of service references.');
        }
        $graph->clear();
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
    $results['analysis compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
