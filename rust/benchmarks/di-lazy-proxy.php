<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveLazyProxyPass;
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

foreach ([ResolveLazyProxyPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_tagged_iterator_walk') || !function_exists('symfony_rust_lazy_proxy_target'))) {
    throw new LogicException('Missing lazy proxy helpers.');
}

class LazyProxyStore
{
}

class LazyProxyConsumer
{
    public function __construct(public LazyProxyStore $store)
    {
    }
}

$results = [];
foreach ([4, 64, 256] as $size) {
    foreach (['plain', 'nested', 'first', 'last', 'mixed', 'dense', 'aliases', 'lazy', 'explicit'] as $kind) {
        $pass = new ResolveLazyProxyPass();
        $builder = new ContainerBuilder();
        $builder->register('store', LazyProxyStore::class)->setLazy('lazy' === $kind);
        $builder->setAlias('alias', 'store');
        $builder->setAlias('outer', 'alias');
        $reference = new Reference('aliases' === $kind ? 'outer' : 'store');
        $pending = [];
        for ($i = 0; $i < $size; ++$i) {
            $consumer = $builder->register('consumer.'.$i);
            if ('nested' === $kind) {
                $consumer->setProperty('child', new Definition(null, [[$reference]]));
                $consumer->addMethodCall('configure', [1, 2, 'literal']);
            } elseif ('plain' !== $kind && ('first' !== $kind || 0 === $i) && ('last' !== $kind || $i === $size - 1) && ('mixed' !== $kind || 0 === $i % 8)) {
                $pending[] = $consumer;
            }
        }
        $count = max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($pending as $definition) {
                $definition->setArguments([new LazyProxyArgument($reference, 'explicit' === $kind ? [Countable::class] : [])]);
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['lazy proxy '.$kind.' '.$size] = $elapsed / $count;
        foreach ($pending as $definition) {
            $value = $definition->getArgument(0);
            if ('lazy' === $kind) {
                if ($reference !== $value) {
                    throw new LogicException('Expected original lazy target.');
                }
            } else {
                $proxy = $builder->getDefinition((string) $value->getValues()[2]);
                if (!$proxy->isLazy() || LazyProxyStore::class !== $proxy->getClass() || ('explicit' === $kind) !== $proxy->hasTag('proxy')) {
                    throw new LogicException('Unexpected proxy definition.');
                }
            }
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $count = max(3, intdiv($iterations, 16 * $size));
    $elapsed = 0;
    for ($i = 0; $i < $count; ++$i) {
        $builder = new ContainerBuilder();
        $builder->register('source', LazyProxyStore::class)->setPublic(true);
        for ($j = 0; $j < $size; ++$j) {
            $builder->register('consumer.'.$j, LazyProxyConsumer::class)->setArguments([new LazyProxyArgument(new Reference('source'))])->setPublic(true);
        }
        $start = hrtime(true);
        $builder->compile();
        $elapsed += hrtime(true) - $start;
        $consumer = $builder->get('consumer.'.($size - 1));
        if (!$consumer instanceof LazyProxyConsumer || !$consumer->store instanceof LazyProxyStore) {
            throw new LogicException('Expected a compiled lazy consumer.');
        }
    }
    $results['lazy proxy compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
