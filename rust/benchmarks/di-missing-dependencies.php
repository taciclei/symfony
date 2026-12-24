<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass;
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

foreach ([RemoveMissingDependenciesPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_missing_dependencies') || !function_exists('symfony_rust_missing_alias'))) {
    throw new LogicException('Missing conditional service helpers.');
}

class ConditionalStore
{
}

$tag = 'container.remove_if_missing';
$pass = new RemoveMissingDependenciesPass();
$results = [];
foreach ([4, 64, 256] as $size) {
    foreach (['plain', 'present', 'alternatives', 'class', 'mixed', 'missing', 'forward', 'reverse', 'alias', 'tree'] as $kind) {
        $elapsed = 0;
        $count = max(4, intdiv($iterations, $size));
        for ($round = 0; $round < $count; ++$round) {
            $builder = new ContainerBuilder();
            $compiler = $builder->getCompiler();
            $builder->register('source', ConditionalStore::class);
            $expected = [];
            for ($i = 0; $i < $size; ++$i) {
                $id = 'item.'.$i;
                $definition = $builder->register($id, ConditionalStore::class);
                if ('plain' === $kind) {
                    continue;
                }
                if ('alias' === $kind) {
                    $builder->setAlias('link.'.$i, $i ? 'link.'.($i - 1) : 'source');
                }
                if ('tree' === $kind) {
                    $builder->setAlias('child.'.$i, $id);
                    $builder->setAlias('leaf.'.$i, 'child.'.$i);
                }
                $definition->addTag($tag, match ($kind) {
                    'present' => ['service' => 'source'],
                    'alternatives' => ['service' => ['missing', 'other', 'source']],
                    'class' => ['class' => ConditionalStore::class],
                    'mixed' => 0 === $i % 8 ? ['class' => ConditionalStore::class] : ['service' => 'source'],
                    'forward' => ['service' => 'item.'.($i - 1)],
                    'reverse' => ['service' => 'item.'.($i + 1)],
                    'alias' => ['service' => 'link.'.$i],
                    default => ['service' => 'missing'],
                });
                if (in_array($kind, ['missing', 'forward', 'reverse', 'tree'], true)) {
                    $expected[] = $id;
                }
                if ('tree' === $kind) {
                    $expected[] = 'leaf.'.$i;
                    $expected[] = 'child.'.$i;
                }
            }
            if ('reverse' === $kind) {
                $expected = array_reverse($expected);
            }
            unset($definition);
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
            if ($expected !== array_keys($builder->getRemovedIds()) || count($expected) !== count($compiler->getLog())) {
                throw new LogicException('Unexpected removal order in '.$kind);
            }
            for ($i = 0; $i < $size; ++$i) {
                if ((bool) $expected === $builder->hasDefinition('item.'.$i) || $builder->hasAlias('leaf.'.$i) || $builder->hasAlias('child.'.$i)) {
                    throw new LogicException('Unexpected retained service in '.$kind);
                }
            }
        }
        $results['conditional '.$kind.' '.$size] = $elapsed / $count;
    }
}

foreach ([4, 64, 256] as $size) {
    $count = max(3, intdiv($iterations, 16 * $size));
    $elapsed = 0;
    for ($round = 0; $round < $count; ++$round) {
        $builder = new ContainerBuilder();
        $builder->register('source', ConditionalStore::class)->setPublic(true);
        for ($i = 0; $i < $size; ++$i) {
            $builder->register('item.'.$i, ConditionalStore::class)
                ->setPublic(true)
                ->addTag($tag, ['service' => $i % 2 ? 'source' : 'absent']);
        }
        $start = hrtime(true);
        $builder->compile();
        $elapsed += hrtime(true) - $start;
        if (!$builder->get('item.1') instanceof ConditionalStore || $builder->has('item.0')) {
            throw new LogicException('Unexpected conditional service in the compiled container.');
        }
    }
    $results['conditional compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
