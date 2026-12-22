<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ReplaceAliasByActualDefinitionPass;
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

foreach ([ReplaceAliasByActualDefinitionPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_alias_replacement')) {
    throw new LogicException('Missing alias replacement helper.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    foreach (['idle', 'public', 'priority', 'single', 'many', 'nested'] as $kind) {
        $pass = new ReplaceAliasByActualDefinitionPass();
        $builder = new ContainerBuilder();
        $builder->register('target')->setPublic(true);
        $builder->getCompiler();
        $arguments = [];
        $rename = in_array($kind, ['single', 'many', 'nested'], true);
        for ($i = 0; $i < $size; ++$i) {
            if ('public' === $kind || 'priority' === $kind) {
                $alias = $builder->setAlias('alias.'.$i, 'target')->setPublic(true);
                if ('priority' === $kind && 0 === $i % 2) {
                    $alias->setDeprecated('app/aliases', '1.0', '');
                }
            } elseif ('many' === $kind) {
                $arguments['key.'.$i] = new Reference('private');
            } else {
                $builder->register('item.'.$i)->setArguments([new Reference('target')]);
            }
        }
        if ('single' === $kind) {
            $arguments = [new Reference('private')];
        } elseif ('nested' === $kind) {
            $arguments = [['key' => new Reference('private')]];
        }
        if ($rename) {
            $consumer = $builder->register('consumer');
        }

        $count = max(8, intdiv(4 * $iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            if ($rename) {
                $builder->register('private');
                $builder->setAlias('primary', 'private')->setPublic(true);
                $consumer->setArguments($arguments);
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['aliases '.$kind.' '.$size] = $elapsed / $count;
        if ($rename) {
            $actual = $consumer->getArguments();
            $last = match ($kind) {
                'many' => $actual['key.'.($size - 1)],
                'nested' => $actual[0]['key'],
                default => $actual[0],
            };
            if ('primary' !== (string) $last || !$builder->hasDefinition('primary') || $builder->hasDefinition('private')
                || $count * ('many' === $kind ? $size : 1) !== count($builder->getCompiler()->getLog())
            ) {
                throw new LogicException('Unexpected replacement or log count.');
            }
        } elseif (!$builder->hasDefinition('target') || ('idle' !== $kind && $size !== count($builder->getAliases()))) {
            throw new LogicException('Unexpected change to public targets.');
        }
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
    $results['aliases compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
