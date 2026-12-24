<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\TagDecoratorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([TagDecoratorPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_tag_decorator_mode') || !function_exists('symfony_rust_tag_decorator_reusable'))) {
    throw new LogicException('Missing tag decorator support.');
}

$pass = new TagDecoratorPass();
$results = [];
foreach (['plain', 'ignored', 'nullable', 'scalar', 'ordered', 'repeated', 'nested', 'reference'] as $kind) {
    foreach ([1, 8, 64] as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        $matched = !in_array($kind, ['plain', 'ignored', 'nullable'], true);
        $priority = 'repeated' === $kind ? -2 : 3;
        $order = 'ordered' === $kind ? [['within' => ['other']], ['alias' => 'template']] : [['alias' => 'template']];
        for ($i = 0; $i < $count; ++$i) {
            $builder = new ContainerBuilder();
            for ($j = 0; $j < $size; ++$j) {
                $builder->register('service.'.$j, stdClass::class)->addTag($matched ? 'target' : 'other');
            }
            if ('plain' !== $kind) {
                $behavior = match ($kind) {
                    'ignored' => ContainerInterface::IGNORE_ON_INVALID_REFERENCE,
                    'nullable' => ContainerInterface::NULL_ON_INVALID_REFERENCE,
                    default => ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE,
                };
                $template = $builder->register('template', stdClass::class)
                    ->addResourceTag('container.tag_decorator', ['decorates_tag' => 'target', 'priority' => 3, 'on_invalid' => $behavior]);
                if ('ordered' === $kind) {
                    $template->addTag('container.decoration_order', ['within' => ['other']])->setArguments([['value' => 'test']]);
                } elseif ('repeated' === $kind) {
                    $template->addResourceTag('container.tag_decorator', ['decorates_tag' => 'target', 'priority' => -2]);
                } elseif ('nested' === $kind || 'reference' === $kind) {
                    $child = 'nested' === $kind ? new Definition(stdClass::class) : new Reference('other');
                    $template->setArguments([$child, $child]);
                }
            }

            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;

            if ($builder->hasDefinition('template') || 1 + ($matched ? 2 : 1) * $size !== count($builder->getDefinitions())) {
                throw new LogicException('Incorrect tag decorator count.');
            }
            $previous = null;
            for ($j = 0; $matched && $j < $size; ++$j) {
                $name = 'service.'.$j;
                $clone = $builder->getDefinition('.decorator.'.$name.'.template');
                if ($clone === $template || [$name, null, $priority] !== $clone->getDecoratedService() || ['container.decoration_order' => $order] !== $clone->getTags()) {
                    throw new LogicException('Incorrect decoration metadata.');
                }
                if ('nested' === $kind || 'reference' === $kind) {
                    [$left, $right] = $clone->getArguments();
                    if ($left !== $right || $left === $previous || $left === $child) {
                        throw new LogicException('Incorrect identity in a decorated service.');
                    }
                    $previous = $left;
                }
            }
        }
        $results['tag decorators '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
