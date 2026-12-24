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

if ('rust' === $mode && !function_exists('symfony_rust_bulk_definitions')) {
    throw new LogicException('Missing native bulk definition check.');
}

class BulkProduct
{
}

$results = [];
foreach ([4, 64, 256, 1024] as $size) {
    foreach (['fresh', 'replace', 'alias', 'excluded', 'removed', 'numeric', 'sparse', 'mixed', 'reused', 'reset', 'copy', 'compile'] as $kind) {
        $full = 'compile' === $kind;
        $count = $full ? max(2, intdiv($iterations, 64 * $size)) : max(4, intdiv($iterations, $size));
        $incoming = [];
        for ($i = 0; $i < $size; ++$i) {
            $id = 'numeric' === $kind ? (string) ($i - 1) : 'product.'.$i;
            $incoming[$id] = (new Definition(BulkProduct::class))->setPublic(true);
            if ('excluded' === $kind) {
                $incoming[$id]->addTag('container.excluded');
            } elseif ('sparse' === $kind && 1 === $i % 3) {
                unset($incoming[$id]);
            }
        }

        $elapsed = 0;
        for ($run = -1; $run < $count; ++$run) {
            $builder = new ContainerBuilder();
            $index = 0;
            if ('reset' === $kind) {
                $builder->register('obsolete', stdClass::class);
            } elseif (in_array($kind, ['replace', 'alias', 'excluded', 'removed', 'mixed', 'reused', 'copy'], true)) {
                foreach ($incoming as $id => $definition) {
                    $action = 'mixed' === $kind ? ['replace', 'alias', 'removed', 'reused', 'fresh'][$index++ % 5] : $kind;
                    if ('alias' === $action) {
                        $builder->setAlias($id, 'previous');
                    } elseif ('reused' === $action || 'copy' === $action) {
                        $builder->setDefinition($id, $definition);
                    } elseif ('fresh' !== $action) {
                        $builder->register($id, stdClass::class);
                        if ('removed' === $action) {
                            $builder->removeDefinition($id);
                        }
                    }
                }
            }

            $reset = 'reset' === $kind || 'copy' === $kind;
            $entries = 'copy' === $kind ? $builder->getDefinitions() : $incoming;
            $expected = $reset ? [] : $builder->getDefinitions();
            foreach ($entries as $id => $definition) {
                $expected[$id] = $definition;
            }

            $start = hrtime(true);
            if ($reset) {
                $builder->setDefinitions($entries);
            } else {
                $builder->addDefinitions($entries);
                if ($full) {
                    $builder->compile();
                }
            }
            $duration = hrtime(true) - $start;
            if ($run >= 0) {
                $elapsed += $duration;
            }

            if ($full) {
                if (!$builder->isCompiled() || !$builder->get('product.0') instanceof BulkProduct || !$builder->get('product.'.($size - 1)) instanceof BulkProduct) {
                    throw new LogicException('Missing compiled product.');
                }
            } elseif ($expected !== $builder->getDefinitions() || $builder->getRemovedIds() || $builder->getAliases()) {
                throw new LogicException('Unexpected definition identity, order or conflict after '.$kind);
            }
        }
        $results['bulk definitions '.$kind.' '.$size] = $elapsed / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
