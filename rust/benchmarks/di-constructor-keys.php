<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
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
foreach ([ContainerBuilder::class, MergeExtensionConfigurationPass::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_constructor_keys')) {
    throw new LogicException('Missing native constructor key support.');
}

final class ConstructorKeyBenchmark
{
    public array $values;

    public function __construct(...$values)
    {
        $this->values = $values;
    }

    public static function make(...$values): self
    {
        return new self(...$values);
    }
}

$results = [];
foreach (['plain', 'named', 'typed', 'duplicates', 'numeric', 'factory'] as $kind) {
    foreach ([1, 8, 64, 256] as $size) {
        $builder = new ContainerBuilder();
        $definition = $builder->register('probe', ConstructorKeyBenchmark::class)->setShared(false)->setPublic(true);
        if ('factory' === $kind) {
            $definition->setFactory([ConstructorKeyBenchmark::class, 'make']);
        }
        $arguments = $expected = [];
        for ($i = 0; $i < $size; ++$i) {
            $name = match ($kind) {
                'duplicates' => 'input'.intdiv($i, 2),
                'numeric' => $i,
                default => 'input'.$i,
            };
            $key = match ($kind) {
                'plain' => $name,
                'typed' => 'int $'.$name,
                'duplicates' => 'type'.$i.'$'.$name,
                default => '$'.$name,
            };
            $arguments[$key] = $expected[$name] = $i;
        }
        $definition->setArguments($arguments);
        $first = $builder->get('probe');
        if ($expected !== $first->values) {
            throw new LogicException('Wrong initial argument order.');
        }
        if ('rust' === $mode && $expected !== symfony_rust_constructor_keys($builder, $arguments)) {
            throw new LogicException('Unexpected native constructor keys.');
        }
        $count = max(8, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $item = $builder->get('probe');
        }
        $results['constructor keys '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if ($item === $first || $expected !== $item->values) {
            throw new LogicException('Unexpected sharing or argument order.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
