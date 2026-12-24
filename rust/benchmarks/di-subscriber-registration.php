<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\RegisterServiceSubscribersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\Attribute\SubscribedService;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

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

foreach ([RegisterServiceSubscribersPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_subscriber_type')) {
    throw new LogicException('Missing subscriber registration helper.');
}

$fixture = new class implements ServiceSubscriberInterface {
    public static array $types;

    public static function getSubscribedServices(): array
    {
        return self::$types;
    }
};

$results = [];
foreach ([4, 32, 128] as $size) {
    foreach (['plain', 'single', 'compound', 'named', 'attributes', 'mixed'] as $kind) {
        $pass = new RegisterServiceSubscribersPass();
        $fixture::$types = match ($kind) {
            'single' => [ArrayObject::class],
            'compound' => ['?Example\Reader|Example\Writer', 'Countable&Traversable', '?Example\Item'],
            'attributes' => [new SubscribedService('product.store', 'App\Store', nullable: true), new SubscribedService('cart', 'App\Cart')],
            default => ['item.store' => 'App\Store', 'billing_method' => '?App\Billing', 'Shop::getProducts' => 'Product', 'read-only' => 'Reader&Countable'],
        };
        $count = max(4, intdiv($iterations, 4 * $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            $builder = new ContainerBuilder();
            $first = null;
            for ($i = 0; $i < $size; ++$i) {
                $definition = $builder->register('consumer.'.$i, $fixture::class);
                if ('plain' !== $kind && ('mixed' !== $kind || 0 === $i % 4)) {
                    $definition->addTag('container.service_subscriber');
                    $first ??= $definition;
                }
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
            if (null === $first) {
                if (1 + $size !== count($builder->getDefinitions())) {
                    throw new LogicException('Unexpected service registration.');
                }
                continue;
            }
            $id = $first->getTag('container.service_subscriber.locator')[0]['id'];
            $prototype = $builder->getDefinition($id)->getFactory()[0];
            $map = $builder->getDefinition((string) $prototype)->getArgument(0);
            if (count($fixture::$types) !== count($map) || 3 !== count($first->getBindings())) {
                throw new LogicException('Unexpected subscriber map.');
            }
        }
        $results['register '.$kind.' '.$size] = $elapsed / $count;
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
    $results['register compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
