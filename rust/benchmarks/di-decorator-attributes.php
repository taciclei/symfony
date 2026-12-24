<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\Compiler\AutowireAsDecoratorPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([AutowireAsDecoratorPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_decorator_attributes')) {
    throw new LogicException('Missing decorator attribute selector.');
}

final class DecoratorPlain
{
}

#[AsDecorator('target')]
final class DecoratorSingle
{
}

#[AsDecorator('target', within: 'one', around: ['two', 'three'])]
final class DecoratorOrdered
{
}

#[AsDecorator('first')]
#[AsDecorator('second', priority: 11)]
final class DecoratorMultiple
{
}

#[AsTagDecorator('flag', priority: 4)]
final class DecoratorTagged
{
}

#[AsTagDecorator('flag', priority: 4)]
#[AsDecorator('first')]
final class DecoratorMixed
{
}

$pass = new AutowireAsDecoratorPass();
$results = [];
foreach (['plain', 'ignored', 'autowired', 'single', 'ordered', 'multiple', 'tagged', 'mixed'] as $kind) {
    $class = match ($kind) {
        'single', 'ignored' => DecoratorSingle::class,
        'ordered' => DecoratorOrdered::class,
        'multiple' => DecoratorMultiple::class,
        'tagged' => DecoratorTagged::class,
        'mixed' => DecoratorMixed::class,
        default => DecoratorPlain::class,
    };
    foreach ([1, 8, 64] as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            $builder = new ContainerBuilder();
            $definitions = [];
            for ($j = 0; $j < $size; ++$j) {
                $id = 'service.'.$j;
                $definition = $builder->register($id, $class)->setAutowired('plain' !== $kind);
                if ('ignored' === $kind) {
                    $definition->addTag('container.ignore_attributes');
                }
                $definitions[$id] = $definition;
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;

            $copies = 'multiple' === $kind || 'mixed' === $kind ? 2 : 1;
            if (1 + $copies * $size !== count($builder->getDefinitions())) {
                throw new LogicException('Unexpected definition count.');
            }
            foreach ($definitions as $id => $original) {
                if ('tagged' === $kind || 2 === $copies) {
                    if ($builder->hasDefinition($id)) {
                        throw new LogicException('The template should have been removed.');
                    }
                    $targets = 'multiple' === $kind ? ['first' => 0, 'second' => 11] : ('mixed' === $kind ? ['first' => 0] : []);
                    foreach ($targets as $name => $priority) {
                        $clone = $builder->getDefinition('.decorator.'.$name.'.'.$id);
                        if ($clone === $original || [$name, null, $priority] !== $clone->getDecoratedService() || [['alias' => $id]] !== $clone->getTag('container.decoration_order')) {
                            throw new LogicException('Unexpected decorated service.');
                        }
                    }
                    if ('multiple' !== $kind) {
                        $clone = $builder->getDefinition('.tag_decorator.flag.'.$id);
                        if ($clone === $original || [['decorates_tag' => 'flag', 'priority' => 4]] !== $clone->getTag('container.tag_decorator') || [['alias' => $id]] !== $clone->getTag('container.decoration_order')) {
                            throw new LogicException('Unexpected tag decorator.');
                        }
                    }
                    continue;
                }
                $target = 'single' === $kind || 'ordered' === $kind ? ['target', null, 0] : null;
                $order = 'ordered' === $kind ? [['within' => ['one'], 'around' => ['two', 'three'], 'priority' => null]] : [];
                if ($original !== $builder->getDefinition($id) || $target !== $original->getDecoratedService() || $order !== $original->getTag('container.decoration_order')) {
                    throw new LogicException('Unexpected decoration metadata.');
                }
            }
        }
        $results['attributes '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
