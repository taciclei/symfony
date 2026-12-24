<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CheckCircularReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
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

foreach ([CheckCircularReferencesPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_reference_cycles')) {
    throw new LogicException('Missing reference graph traversal.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    $names = array_map(static fn (int $i) => 'service.'.$i, range(0, $size));
    foreach (['chain', 'diamond', 'lazy', 'weak', 'numeric', 'cycle'] as $kind) {
        $container = new ContainerBuilder();
        $graph = $container->getCompiler()->getServiceReferenceGraph();
        $value = new Definition(stdClass::class);
        for ($i = 0; $i < $size; ++$i) {
            $from = 'numeric' === $kind ? (string) $i : $names[$i];
            $to = 'numeric' === $kind ? (string) ($i + 1) : $names[$i + 1];
            $graph->connect($from, $value, $to, $value, lazy: 'lazy' === $kind, weak: 'weak' === $kind);
            if ('diamond' === $kind && $i + 2 <= $size) {
                $graph->connect($from, $value, $names[$i + 2], $value);
            }
        }
        $cyclic = 'cycle' === $kind;
        if ($cyclic) {
            $graph->connect($names[$size], $value, $names[1], $value);
        }
        $pass = new CheckCircularReferencesPass();
        $count = max(8, intdiv(4 * $iterations, $size));
        $caught = 0;
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            try {
                $pass->process($container);
            } catch (ServiceCircularReferenceException $e) {
                ++$caught;
            }
        }
        $results['graph '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if ($caught !== ($cyclic ? $count : 0) || ($cyclic && ($names[1] !== $e->getServiceId() || $size + 1 !== count($e->getPath())))) {
            throw new LogicException('Unexpected cycle result.');
        }
        $checked = (new ReflectionProperty($pass, 'checkedNodes'))->getValue($pass);
        if (count($checked) !== (in_array($kind, ['lazy', 'weak', 'cycle'], true) ? 0 : $size)) {
            throw new LogicException('Unexpected number of checked services.');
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
    $results['graph compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
