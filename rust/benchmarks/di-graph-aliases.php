<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

if ('rust' === $mode && !function_exists('symfony_rust_connect_aliases')) {
    throw new LogicException('Missing alias graph writer.');
}

$results = [];
foreach ([1, 4, 64, 256] as $size) {
    foreach (['direct', 'missing', 'chain', 'reverse', 'consumers', 'numeric'] as $kind) {
        $builder = new ContainerBuilder();
        $target = $builder->register('target');
        $aliases = [];
        for ($i = 0; $i < $size; ++$i) {
            $id = 'numeric' === $kind ? (string) $i : 'alias.'.$i;
            $next = match ($kind) {
                'missing' => 'absent',
                'chain', 'consumers' => $i ? 'alias.'.($i - 1) : 'target',
                'reverse' => $i + 1 === $size ? 'target' : 'alias.'.($i + 1),
                default => 'target',
            };
            $aliases[] = $builder->setAlias($id, $next);
            if ('consumers' === $kind) {
                $builder->register('user.'.$i)->addArgument(new Reference($id));
            }
        }

        $pass = new AnalyzeServiceReferencesPass();
        $pass->process($builder);
        $count = max(4, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $pass->process($builder);
        }
        $results['aliases '.$kind.' '.$size] = (hrtime(true) - $start) / $count;

        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        if ('missing' === $kind) {
            if ($graph->getNodes()) {
                throw new LogicException('Missing targets created nodes.');
            }

            continue;
        }
        $node = $graph->getNode('target');
        $in = $node->getInEdges();
        if ($target !== $node->getValue() || count($in) !== ('consumers' === $kind ? 2 * $size : $size)) {
            throw new LogicException('Unexpected alias target or edge count.');
        }
        foreach ($aliases as $index => $alias) {
            if ($in[$index]->getSourceNode()->getValue() !== $alias || null !== $in[$index]->getValue()) {
                throw new LogicException('Alias edge order or value changed.');
            }
        }
        $graph->clear();
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
