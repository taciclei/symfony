<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResolveDecoratorStackPass;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([ResolveDecoratorStackPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_decorator_stacks')) {
    throw new LogicException('Missing decorator stack collector.');
}

$pass = new ResolveDecoratorStackPass();
$results = [];
foreach (['plain', 'tags', 'flat', 'references', 'nested', 'chain'] as $kind) {
    $sizes = match ($kind) {
        'plain', 'tags' => [4, 64, 512],
        'chain' => [2, 8, 32],
        default => [1, 8, 64],
    };
    foreach ($sizes as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            $builder = new ContainerBuilder();
            $expected = [];
            if ('plain' === $kind || 'tags' === $kind) {
                for ($j = 0; $j < $size; ++$j) {
                    $definition = $builder->register('ordinary.'.$j, stdClass::class);
                    if ('tags' === $kind) {
                        $definition->addTag('other');
                    }
                }
            } elseif ('chain' === $kind) {
                $target = 'end';
                for ($j = $size - 1; $j >= 0; --$j) {
                    $builder->setDefinition('level'.$j, (new ChildDefinition(''))->addTag('container.stack')->setArguments([new Reference($target)]));
                    $target = 'level'.$j;
                }
                $target = 'end';
                for ($j = $size - 1; $j >= 0; --$j) {
                    $name = '.level'.$j.'.0'.$target;
                    $expected[$name] = $target;
                    $target = $name;
                }
                $outer = $target;
            } else {
                $members = [];
                for ($j = 0; $j < $size; ++$j) {
                    $name = '.stack.layer'.$j;
                    if ('flat' === $kind) {
                        $members['layer'.$j] = $expected[$name] = new Definition(stdClass::class);
                    } elseif ('references' === $kind) {
                        $members['layer'.$j] = $j % 2 ? new Reference('leaf') : new Alias('leaf');
                        $expected[$name.'leaf'] = 'leaf';
                    } else {
                        $members['layer'.$j] = new Reference('other');
                        $expected[$name.'.other.a'] = '.other.a';
                        $expected[$name.'.other.b'] = '.other.b';
                    }
                }
                $outer = array_key_first($expected);
                $builder->setDefinition('stack', (new ChildDefinition(''))->addTag('container.stack')->setArguments($members));
                if ('nested' === $kind) {
                    $builder->setDefinition('other', (new ChildDefinition(''))->addTag('container.stack')->setArguments(['a' => new Definition(), 'b' => new Definition()]));
                }
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;

            if (!$expected) {
                if (!$builder->hasDefinition('ordinary.'.($size - 1))) {
                    throw new LogicException('Lost an ordinary service.');
                }
                continue;
            }
            if ($outer !== (string) $builder->getAlias('chain' === $kind ? 'level0' : 'stack')) {
                throw new LogicException('Unexpected outer alias for '.$kind);
            }
            foreach ($expected as $name => $member) {
                $resolved = $builder->getDefinition($name);
                if (is_string($member) ? $member !== $resolved->getParent() : $member !== $resolved) {
                    throw new LogicException('Incorrect parent or definition for '.$name);
                }
            }
        }
        $results['stacks '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
