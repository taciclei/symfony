<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CheckFactoryBuilderCircularReferencePass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([CheckFactoryBuilderCircularReferencePass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_factory_builder_cycle')) {
    throw new LogicException('Missing factory builder support.');
}

$pass = new CheckFactoryBuilderCircularReferencePass();
$results = [];
foreach (['plain', 'static', 'empty', 'inline', 'named', 'alias', 'nested', 'lazy', 'cycle', 'indirect'] as $kind) {
    foreach ([1, 8, 64] as $size) {
        $container = new ContainerBuilder();
        $expected = null;
        for ($i = 0; $i < $size; ++$i) {
            $id = 'product.'.$i;
            $product = $container->register($id);
            if ('plain' === $kind) {
                continue;
            }
            if ('static' === $kind) {
                $product->setFactory(['Item', 'build']);
                continue;
            }

            $inline = 'inline' === $kind;
            $maker = 'maker.'.$i;
            $builder = $inline ? new Definition() : $container->register($maker);
            $target = $inline ? $builder : new Reference($maker);
            if ('alias' === $kind) {
                $container->setAlias('alias.'.$i, $maker);
                $target = new Reference('alias.'.$i);
            }
            $product->setFactory([$target, 'build']);
            if ('empty' === $kind) {
                continue;
            }

            $last = $i === $size - 1;
            $link = 'child.'.$i;
            $container->register($link)->setLazy('lazy' === $kind)->setProperties(['value' => new Reference($id)]);
            if ('cycle' === $kind && $last) {
                $builder->setConfigurator(new Reference($id));
                $expected = [$id, $maker, $id];
            } elseif ('indirect' === $kind && $last) {
                $container->getDefinition($link)->addArgument(new Reference($id));
                $builder->setProperty('item', new Reference($link));
                $expected = [$id, $maker, $link, $id];
            } elseif ('nested' === $kind) {
                $builder->addMethodCall('set', [[(new Definition())->setConfigurator(new Reference($link))]]);
            } else {
                $builder->setProperty('item', new Reference($link));
            }
        }

        if ('rust' === $mode && ($expected ?? true) !== symfony_rust_factory_builder_cycle($container)) {
            throw new LogicException('Unexpected native factory check.');
        }
        $count = max(8, intdiv($iterations, $size));
        $errors = 0;
        $path = null;
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            try {
                $pass->process($container);
            } catch (ServiceCircularReferenceException $e) {
                ++$errors;
                $path = $e->getPath();
            }
        }
        $elapsed = hrtime(true) - $start;
        if ($path !== $expected || $errors !== (null === $expected ? 0 : $count)) {
            throw new LogicException('Unexpected factory builder cycle.');
        }
        $results['builder '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
