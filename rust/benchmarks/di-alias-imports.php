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
use Symfony\Component\DependencyInjection\ContainerBuilder;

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

foreach ([ContainerBuilder::class, Alias::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_alias_imports')) {
    throw new LogicException('Missing native alias import check.');
}

class AliasProduct
{
}

$results = [];
foreach ([4, 64, 256, 1024] as $size) {
    foreach (['fresh', 'replace', 'service', 'strings', 'removed', 'numeric', 'sparse', 'mixed', 'reused', 'reset', 'merge', 'compile'] as $kind) {
        $full = 'compile' === $kind;
        $count = $full ? max(2, intdiv($iterations, 64 * $size)) : max(4, intdiv($iterations, $size));
        $source = new ContainerBuilder();
        $incoming = [];
        for ($i = 0; $i < $size; ++$i) {
            $id = 'numeric' === $kind ? (string) ($i - 1) : 'alias.'.$i;
            $alias = $source->setAlias($id, 'product')->setPublic(true);
            $incoming[$id] = 'strings' === $kind ? 'product' : $alias;
            if ('sparse' === $kind && 1 === $i % 3) {
                unset($incoming[$id]);
            }
        }

        $elapsed = 0;
        for ($run = -1; $run < $count; ++$run) {
            $builder = new ContainerBuilder();
            $builder->register('product', AliasProduct::class)->setPublic(true);
            $index = 0;
            if ('reset' === $kind) {
                $builder->setAlias('obsolete', 'product');
            } elseif (in_array($kind, ['replace', 'service', 'removed', 'mixed', 'reused'], true)) {
                foreach ($incoming as $id => $alias) {
                    $action = 'mixed' === $kind ? ['replace', 'service', 'removed', 'reused', 'fresh'][$index++ % 5] : $kind;
                    if ('replace' === $action || 'removed' === $action) {
                        $builder->setAlias($id, 'previous');
                        if ('removed' === $action) {
                            $builder->removeAlias($id);
                        }
                    } elseif ('service' === $action) {
                        $builder->register($id, stdClass::class);
                    } elseif ('reused' === $action) {
                        $builder->setAlias($id, $alias);
                    }
                }
            }

            $expected = $builder->getAliases();
            if ('reset' === $kind) {
                $expected = [];
            }
            foreach ($incoming as $id => $alias) {
                $expected[$id] = $alias;
            }
            $start = hrtime(true);
            if ('merge' === $kind || $full) {
                $builder->merge($source);
                if ($full) {
                    $builder->compile();
                }
            } elseif ('reset' === $kind) {
                $builder->setAliases($incoming);
            } else {
                $builder->addAliases($incoming);
            }
            $duration = hrtime(true) - $start;
            if ($run >= 0) {
                $elapsed += $duration;
            }

            $actual = $builder->getAliases();
            if ('strings' === $kind) {
                foreach ($actual as $id => $alias) {
                    if ($alias->isPublic()) {
                        throw new LogicException('Expected a private alias.');
                    }
                    $actual[$id] = (string) $alias;
                }
            }
            if ($full) {
                if (!$builder->isCompiled() || !$builder->get('alias.0') instanceof AliasProduct) {
                    throw new LogicException('Missing compiled product.');
                }
            } elseif ($expected !== $actual || $builder->getRemovedIds() || ['service_container', 'product'] !== array_keys($builder->getDefinitions())) {
                throw new LogicException('Unexpected alias identity, order or conflict after '.$kind);
            }
        }
        $results['alias import '.$kind.' '.$size] = $elapsed / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
