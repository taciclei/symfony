<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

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

if ('rust' === $mode && !function_exists('symfony_rust_definition_imports')) {
    throw new LogicException('Missing native definition import check.');
}

class ImportedProduct
{
}

$results = [];
foreach ([4, 64, 256, 1024] as $size) {
    foreach (['fresh', 'populated', 'numeric', 'sparse', 'excluded', 'mixed', 'replace', 'aliases', 'removed', 'missing', 'overlap', 'compile'] as $kind) {
        $full = 'compile' === $kind;
        $count = $full ? max(2, intdiv($iterations, 64 * $size)) : max(4, intdiv($iterations, $size));
        $source = new ContainerBuilder();
        $keep = [];
        for ($i = 0; $i < $size; ++$i) {
            $id = 'numeric' === $kind ? (string) ($i - 1) : 'product.'.$i;
            $definition = $source->register($id, ImportedProduct::class)->setPublic(true);
            if ('missing' === $kind || 'overlap' === $kind && $i % 6 >= 4) {
                $definition->addTag('container.excluded');
            } elseif ('sparse' === $kind && 1 === $i % 3) {
                $source->removeDefinition($id);
            } elseif ('excluded' === $kind || 'mixed' === $kind && 0 === $i % 3 || 'overlap' === $kind && 2 === $i % 6) {
                $definition->addTag('container.excluded');
                $keep[$id] = new Definition(stdClass::class);
            }
        }

        $original = $source->getDefinitions();
        $elapsed = 0;
        for ($run = -1; $run < $count; ++$run) {
            $builder = new ContainerBuilder();
            if ($full) {
                // Compilation can mutate the input definitions.
                foreach ($original as $id => $definition) {
                    $source->setDefinition($id, clone $definition);
                }
            }
            if ('populated' === $kind) {
                for ($i = 0; $i < $size; ++$i) {
                    $builder->register('existing.'.$i, stdClass::class);
                }
                $builder->setAlias('other', 'existing.0');
                $builder->register('removed', stdClass::class);
                $builder->removeDefinition('removed');
            }
            $builder->addDefinitions($keep);
            if (in_array($kind, ['replace', 'aliases', 'removed', 'overlap'], true)) {
                for ($i = 0; $i < $size; ++$i) {
                    $id = 'product.'.$i;
                    $action = 'overlap' === $kind ? ['fresh', 'replace', 'keep', 'aliases', 'removed', 'missing'][$i % 6] : $kind;
                    if ('aliases' === $action) {
                        $builder->setAlias($id, 'service_container');
                    } elseif ('replace' === $action || 'removed' === $action) {
                        $builder->register($id, stdClass::class);
                        if ('removed' === $action) {
                            $builder->removeDefinition($id);
                        }
                    }
                }
            }

            $expected = $builder->getDefinitions();
            foreach ($source->getDefinitions() as $id => $definition) {
                if (!isset($keep[$id])) {
                    $expected[$id] = $definition;
                }
            }
            $start = hrtime(true);
            $builder->merge($source);
            if ($full) {
                $builder->compile();
            }
            $duration = hrtime(true) - $start;
            if ($run >= 0) {
                $elapsed += $duration;
            }

            if ($full) {
                if (!$builder->isCompiled() || !$builder->get('product.0') instanceof ImportedProduct) {
                    throw new LogicException('Expected a compiled product.');
                }
            } elseif ($expected !== $builder->getDefinitions()
                || ('populated' === $kind ? ['removed' => true] : []) !== $builder->getRemovedIds()
                || ('populated' === $kind ? ['other'] : []) !== array_keys($builder->getAliases())) {
                throw new LogicException('Unexpected service order or identity after '.$kind);
            }
        }
        $results['import '.$kind.' '.$size] = $elapsed / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
