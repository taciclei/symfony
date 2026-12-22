<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\RemoveAbstractDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\RemovePrivateAliasesPass;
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

foreach ([RemoveAbstractDefinitionsPass::class, RemovePrivateAliasesPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_plain_abstract') || !function_exists('symfony_rust_abstract_removal') || !function_exists('symfony_rust_alias_removal'))) {
    throw new LogicException('Missing removal helpers.');
}

class RemovalService
{
}

$results = [];
foreach ([4, 64, 256] as $size) {
    foreach (['abstract', 'aliases'] as $group) {
        $aliases = 'aliases' === $group;
        $pass = $aliases ? new RemovePrivateAliasesPass() : new RemoveAbstractDefinitionsPass();
        foreach (['keep', 'first', 'last', 'mixed', 'dense'] as $kind) {
            $count = max(4, intdiv($iterations, $size));
            $elapsed = 0;
            $removed = [];
            for ($i = 0; $i < $size; ++$i) {
                $removed['item.'.$i] = match ($kind) {
                    'keep' => false,
                    'first' => 0 === $i,
                    'last' => $size - 1 === $i,
                    'mixed' => 0 === $i % 8,
                    'dense' => true,
                };
            }
            $expected = array_keys(array_filter($removed));
            for ($round = 0; $round < $count; ++$round) {
                $builder = new ContainerBuilder();
                $compiler = $builder->getCompiler();
                foreach ($removed as $id => $remove) {
                    if ($aliases) {
                        $builder->setAlias($id, 'source')->setPublic(!$remove);
                    } else {
                        $builder->register($id, RemovalService::class)->setAbstract($remove)->setArguments([['text', 2, true]]);
                    }
                }
                $start = hrtime(true);
                $pass->process($builder);
                $elapsed += hrtime(true) - $start;
                if ($expected !== array_keys($builder->getRemovedIds()) || count($expected) !== count($compiler->getLog())) {
                    throw new LogicException('Unexpected removal order.');
                }
                foreach ($removed as $id => $remove) {
                    if ($remove === ($aliases ? $builder->hasAlias($id) : $builder->hasDefinition($id))) {
                        throw new LogicException('Unexpected retained entry.');
                    }
                }
            }
            $results['remove '.$group.' '.$kind.' '.$size] = $elapsed / $count;
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $count = max(3, intdiv($iterations, 16 * $size));
    $elapsed = 0;
    for ($round = 0; $round < $count; ++$round) {
        $builder = new ContainerBuilder();
        $builder->register('source', RemovalService::class)->setPublic(true);
        for ($i = 0; $i < $size; ++$i) {
            $builder->register('base.'.$i, RemovalService::class)->setAbstract(true);
            $builder->setAlias('alias.'.$i, 'source');
        }
        $start = hrtime(true);
        $builder->compile();
        $elapsed += hrtime(true) - $start;
        if (!$builder->get('source') instanceof RemovalService || $builder->has('base.0') || $builder->has('alias.0')) {
            throw new LogicException('Unexpected service in the compiled container.');
        }
    }
    $results['remove compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
