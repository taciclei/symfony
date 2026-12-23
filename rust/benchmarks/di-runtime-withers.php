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
foreach ([ContainerBuilder::class, MergeExtensionConfigurationPass::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_runtime_withers') || !function_exists('symfony_rust_runtime_setter'))) {
    throw new LogicException('Missing native method call support.');
}

final class RuntimeWitherBenchmark
{
    public int $count = 0;

    public function append(mixed $value): void
    {
        $this->count += is_int($value) ? $value : strlen($value);
    }

    public function replace(int $value): self
    {
        $next = clone $this;
        $next->append($value);

        return $next;
    }
}

$results = [];
foreach (['setters', 'first', 'last', 'strings', 'parameters', 'references'] as $kind) {
    foreach ([1, 8, 64, 256] as $size) {
        $builder = new ContainerBuilder();
        $builder->setParameter('label', 'one');
        $builder->set('text', new class implements Stringable {
            public function __toString(): string
            {
                return 'item';
            }
        });
        $definition = $builder->register('probe', RuntimeWitherBenchmark::class)->setShared(false)->setPublic(true);
        $expected = 0;
        $replacement = null;
        for ($i = 0; $i < $size; ++$i) {
            $clone = 'first' === $kind && 0 === $i || 'last' === $kind && $size - 1 === $i;
            if ($clone) {
                $replacement = $i;
            }
            $argument = match ($kind) {
                'strings' => 'plain',
                'parameters' => 0 === $i % 4 ? '%label%' : 1,
                'references' => 0 === $i % 4 ? new Reference('text') : 1,
                default => 1,
            };
            $expected += match (true) {
                $argument instanceof Reference => 4,
                '%label%' === $argument => 3,
                'plain' === $argument => 5,
                default => 1,
            };
            $definition->addMethodCall($clone ? 'replace' : 'append', [$argument], $clone);
        }
        $first = $builder->get('probe');
        if ($expected !== $first->count) {
            throw new LogicException('Wrong initial result.');
        }
        if ('rust' === $mode && function_exists('symfony_rust_runtime_setter')) {
            $calls = $definition->getMethodCalls();
            if ([$replacement, $calls[$size - 1]] !== symfony_rust_runtime_withers($calls)
                || ('parameters' !== $kind && 'references' !== $kind) !== symfony_rust_runtime_setter($builder, $calls[0])) {
                throw new LogicException('Unexpected method classification.');
            }
        }
        $count = max(8, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $item = $builder->get('probe');
        }
        $results['runtime withers '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if ($item === $first || $expected !== $item->count) {
            throw new LogicException('Unexpected sharing or setter result.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
