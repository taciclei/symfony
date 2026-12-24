<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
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

foreach ([ContainerBuilder::class, Definition::class, Alias::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_finalize_ids')) {
    throw new LogicException('Missing native service finalization.');
}

$noop = new class extends MergeExtensionConfigurationPass {
    public function process(ContainerBuilder $container): void
    {
    }
};

$results = [];
foreach ([4, 64, 256] as $size) {
    foreach (['private', 'public', 'mixed', 'aliases', 'hidden', 'numeric', 'removed', 'sparse', 'tracked', 'compile'] as $kind) {
        $full = 'compile' === $kind;
        $count = $full ? max(2, intdiv($iterations, 32 * $size)) : max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($run = -1; $run < $count; ++$run) {
            $builder = new ContainerBuilder();
            $builder->setResourceTracking('tracked' === $kind);
            if (!$full) {
                // Preserve compile() and parameter freezing but isolate the final scans.
                $config = $builder->getCompilerPassConfig();
                $config->setMergePass($noop);
                $config->setBeforeOptimizationPasses([]);
                $config->setOptimizationPasses([]);
                $config->setBeforeRemovingPasses([]);
                $config->setRemovingPasses([]);
                $config->setAfterRemovingPasses([]);
                $builder->register('target', stdClass::class)->setPublic(true);
            }

            $expected = $definitions = $aliases = $refs = [];
            for ($i = 0; $i < $size; ++$i) {
                $id = match ($kind) {
                    'hidden' => '.hidden.'.$i,
                    'numeric' => (string) $i,
                    default => 'service.'.$i,
                };
                if ('aliases' === $kind || ('mixed' === $kind && 1 === $i % 4)) {
                    $public = 0 === $i % 5;
                    $builder->setAlias($id, new Alias('target', $public));
                    if (!$public) {
                        $aliases[$id] = true;
                    }
                    continue;
                }

                $public = 'public' === $kind || ('mixed' === $kind && 2 === $i % 4);
                $builder->register($id, stdClass::class)->setPublic($public);
                if ($full) {
                    $refs[] = new Reference($id);
                }
                if ('removed' === $kind) {
                    $builder->register('old.'.$i);
                    $builder->removeDefinition('old.'.$i);
                    $expected['old.'.$i] = true;
                }
                if ('sparse' === $kind && 1 === $i % 3) {
                    $builder->removeDefinition($id);
                    $expected[$id] = true;
                } elseif (!$public && 'hidden' !== $kind) {
                    $definitions[$id] = true;
                }
            }
            if ($full) {
                // Two consumers keep each private service in the compiled table.
                foreach (['reader', 'writer'] as $id) {
                    $builder->register($id, ArrayObject::class)->setPublic(true)->addArgument($refs);
                }
            }

            $start = hrtime(true);
            $builder->compile();
            $duration = hrtime(true) - $start;
            if ($run >= 0) {
                $elapsed += $duration;
            }
            if ($expected + $definitions + $aliases !== $builder->getRemovedIds()
                || ($full && ($size !== count($builder->get('reader')) || $builder->get('reader')[0] !== $builder->get('writer')[0]))) {
                throw new LogicException('Unexpected finalization for '.$kind);
            }
        }
        $results['finalize '.$kind.' '.$size] = $elapsed / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
