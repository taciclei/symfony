<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CheckExceptionOnInvalidReferenceBehaviorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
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

foreach ([CheckExceptionOnInvalidReferenceBehaviorPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_required_references')) {
    throw new LogicException('Missing required reference helper.');
}

$results = [];
foreach ([4, 64, 512] as $size) {
    foreach (['direct', 'alias', 'optional', 'nested', 'mixed', 'missing'] as $kind) {
        $pass = new CheckExceptionOnInvalidReferenceBehaviorPass();
        $builder = new ContainerBuilder();
        $builder->register('target')->setPublic(true);
        $builder->setAlias('alias', 'target');
        for ($i = 0; $i < $size; ++$i) {
            $arguments = match ($kind) {
                'alias' => [new Reference('alias')],
                'optional' => [new Reference('unknown', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)],
                'nested' => [['key' => [new Reference('target')]]],
                default => [new Reference('target')],
            };
            $builder->register('consumer.'.$i)->setArguments($arguments);
        }
        if ('mixed' === $kind) {
            $builder->register('custom')->setArguments([new class('target') extends Reference {}]);
        } elseif ('missing' === $kind) {
            $builder->register('broken')->setArguments([new Reference('targat')]);
        }

        $count = max(8, intdiv(4 * $iterations, $size));
        $elapsed = $errors = 0;
        for ($i = 0; $i < $count; ++$i) {
            $start = hrtime(true);
            try {
                $pass->process($builder);
                $elapsed += hrtime(true) - $start;
            } catch (ServiceNotFoundException $e) {
                $elapsed += hrtime(true) - $start;
                if ('broken' !== $e->getSourceId() || ['target'] !== $e->getAlternatives()) {
                    throw $e;
                }
                ++$errors;
            }
        }
        if (('missing' === $kind ? $count : 0) !== $errors || !$builder->hasDefinition('target')) {
            throw new LogicException('Unexpected reference check.');
        }
        $results['required '.$kind.' '.$size] = $elapsed / $count;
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
    $results['required compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
