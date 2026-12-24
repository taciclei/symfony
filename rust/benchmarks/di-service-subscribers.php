<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Compiler\ResolveServiceSubscribersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ServiceProviderInterface;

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

foreach ([ResolveServiceSubscribersPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_subscriber_plan')) {
    throw new LogicException('Missing subscriber helper.');
}

$results = [];
$tag = 'container.service_subscriber.locator';
foreach ([4, 64, 512] as $size) {
    foreach (['plain', 'constructor', 'properties', 'methods', 'mixed', 'scoped'] as $kind) {
        $pass = new ResolveServiceSubscribersPass();
        $builder = new ContainerBuilder();
        $definitions = $references = $nested = [];
        for ($i = 0; $i < $size; ++$i) {
            $references[$i] = new Reference($i % 2 ? ContainerInterface::class : ServiceProviderInterface::class);
            $definitions[$i] = $builder->register('consumer.'.$i)->setPublic(true);
            if ('scoped' === $kind) {
                $nested[$i] = new Definition('Inner', [$references[$i]]);
            }
        }

        $count = max(8, intdiv(4 * $iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($definitions as $i => $definition) {
                $reference = $references[$i];
                if ('plain' !== $kind && ('mixed' !== $kind || 0 === $i % 4)) {
                    $definition->addTag($tag, ['id' => 'locator.'.$i]);
                }
                match ($kind) {
                    'properties' => $definition->setProperties(['container' => $reference, 'value' => 123]),
                    'methods' => $definition->setMethodCalls([['setContainer', [$reference]]]),
                    'scoped' => $definition->setArguments([$nested[$i], $reference]),
                    default => $definition->setArguments([$reference, 'unchanged']),
                };
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['subscriber '.$kind.' '.$size] = $elapsed / $count;
        foreach ($definitions as $i => $definition) {
            $item = match ($kind) {
                'properties' => $definition->getProperties()['container'],
                'methods' => $definition->getMethodCalls()[0][1][0],
                'scoped' => $definition->getArgument(1),
                default => $definition->getArgument(0),
            };
            $unchanged = 'plain' === $kind || ('mixed' === $kind && 0 !== $i % 4);
            if ($definition->hasTag($tag) || ($unchanged ? $references[$i] !== $item : 'locator.'.$i !== (string) $item)
                || ('scoped' === $kind && $nested[$i]->getArgument(0) !== $references[$i])
            ) {
                throw new LogicException('Unexpected subscriber reference.');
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
    $results['subscriber compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
