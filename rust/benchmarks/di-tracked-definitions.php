<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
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

foreach ([ContainerBuilder::class, Definition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_next_resource')) {
    throw new LogicException('Missing native resource traversal.');
}

$noop = new class extends MergeExtensionConfigurationPass {
    public function process(ContainerBuilder $container): void
    {
    }
};

class TrackedProduct
{
}

$reflectors = new ReflectionProperty(ContainerBuilder::class, 'classReflectors');
$results = [];
foreach ([4, 64, 256, 1024] as $size) {
    foreach (['ordinary', 'first', 'middle', 'last', 'every16', 'alternate', 'all', 'numeric', 'sparse', 'compile'] as $kind) {
        $full = 'compile' === $kind;
        $count = $full ? max(2, intdiv($iterations, 64 * $size)) : max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($run = -1; $run < $count; ++$run) {
            $builder = new ContainerBuilder();
            if (!$full) {
                // Keep resource registration and parameter freezing in the timer.
                $config = $builder->getCompilerPassConfig();
                $config->setMergePass($noop);
                $config->setBeforeOptimizationPasses([]);
                $config->setOptimizationPasses([]);
                $config->setBeforeRemovingPasses([]);
                $config->setRemovingPasses([]);
                $config->setAfterRemovingPasses([]);
            }

            $removed = [];
            $expected = [];
            for ($i = 0; $i < $size; ++$i) {
                $id = 'numeric' === $kind ? (string) ($i - 1) : 'product.'.$i;
                $lazy = match ($kind) {
                    'ordinary' => false,
                    'first' => 0 === $i,
                    'middle' => intdiv($size, 2) === $i,
                    'last' => $size - 1 === $i,
                    'alternate' => 0 === $i % 2,
                    'all' => true,
                    default => 0 === $i % 16,
                };
                $class = $full ? TrackedProduct::class : [stdClass::class, ArrayObject::class, ArrayIterator::class][$i % 3];
                $builder->register($id, $class)->setPublic(true)->setLazy($lazy);
                if ('sparse' === $kind && 1 === $i % 3) {
                    $builder->removeDefinition($id);
                    $removed[$id] = true;
                } elseif ($lazy) {
                    $expected[$class] = true;
                }
            }
            $start = hrtime(true);
            $builder->compile();
            $duration = hrtime(true) - $start;
            if ($run >= 0) {
                $elapsed += $duration;
            }
            $seen = $reflectors->getValue($builder);
            if ($removed !== $builder->getRemovedIds() || !$builder->isCompiled()) {
                throw new LogicException('Unexpected container state after '.$kind);
            }
            foreach ($full ? [TrackedProduct::class] : [stdClass::class, ArrayObject::class, ArrayIterator::class] as $class) {
                if (isset($expected[$class]) !== isset($seen[$class])) {
                    throw new LogicException('Unexpected reflection for '.$kind.' and '.$class);
                }
            }
            if ($full && (!$builder->get('product.0') instanceof TrackedProduct || !$builder->get('product.1') instanceof TrackedProduct)) {
                throw new LogicException('Unexpected lazy or ordinary service.');
            }
        }
        $results['tracking '.$kind.' '.$size] = $elapsed / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
