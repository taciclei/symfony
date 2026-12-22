<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ResolveParameterPlaceHoldersPass;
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

foreach ([ResolveParameterPlaceHoldersPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_parameter_walk')) {
    throw new LogicException('Missing parameter pass helper.');
}

$results = [];
foreach ([4, 64, 256] as $size) {
    foreach (['plain', 'references', 'nested', 'first', 'last', 'mixed', 'dense', 'indexed'] as $kind) {
        $builder = new ContainerBuilder();
        $builder->setParameter('text', 'converted');
        $builder->setParameter('port', 8061);
        $builder->setParameter('flag', false);
        $builder->setParameter('nothing', null);
        $pass = new ResolveParameterPlaceHoldersPass();
        $pending = [];
        $expected = ['converted', 8061, false, null];
        $values = ['%text%', '%port%', '%flag%', '%nothing%'];
        if ('indexed' === $kind) {
            $expected = array_combine(['a', 'b', 'c', 'd'], $expected);
            $values = array_combine(['a', 'b', 'c', 'd'], $values);
        }
        for ($i = 0; $i < $size; ++$i) {
            $definition = $builder->register('consumer.'.$i, stdClass::class);
            if (match ($kind) {
                'first' => 0 === $i,
                'last' => $size - 1 === $i,
                'mixed' => 0 === $i % 8,
                'dense', 'indexed' => true,
                default => false,
            }) {
                $pending[] = $definition;
            } elseif ('references' === $kind) {
                $definition->setArguments([new Reference('source'), 'literal', 42]);
            } elseif ('nested' === $kind) {
                $definition->setProperties(['nested' => new Definition(null, [['literal', 42]])])->addMethodCall('init', [new Reference('source')]);
            }
        }
        $count = max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($pending as $definition) {
                $definition->setArguments($values);
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['parameters '.$kind.' '.$size] = $elapsed / $count;
        foreach ($pending as $definition) {
            if ($expected !== $definition->getArguments()) {
                throw new LogicException('Unexpected placeholder values.');
            }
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
    $results['parameters compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
