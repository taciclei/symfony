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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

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

if ('rust' === $mode && !function_exists('symfony_rust_runtime_receivers')) {
    throw new LogicException('Missing native factory and configurator support.');
}

final class ReceiverBenchmarkProduct
{
    public bool $configured = false;

    public function __construct(public int $value)
    {
    }
}

final class ReceiverBenchmarkSource
{
    public static function create(int $value): ReceiverBenchmarkProduct
    {
        return new ReceiverBenchmarkProduct($value);
    }

    public static function configure(ReceiverBenchmarkProduct $item): void
    {
        $item->configured = true;
    }

    public function make(int $value): ReceiverBenchmarkProduct
    {
        return new ReceiverBenchmarkProduct($value);
    }

    public function apply(ReceiverBenchmarkProduct $item): void
    {
        $item->configured = true;
    }
}

$results = [];
foreach (['factory', 'configurator', 'both'] as $operation) {
    foreach (['static', 'parameter', 'reference', 'typed', 'alias', 'chain', 'inline', 'unshared'] as $kind) {
        $builder = new ContainerBuilder();
        $builder->set('source', $source = new ReceiverBenchmarkSource());
        $builder->setAlias('one', 'source');
        $builder->setAlias('two', 'one');
        $builder->setParameter('name', ReceiverBenchmarkSource::class);
        $builder->register('fresh', ReceiverBenchmarkSource::class)->setShared(false);
        $target = match ($kind) {
            'static' => ReceiverBenchmarkSource::class,
            'parameter' => '%name%',
            'reference' => new Reference('source'),
            'typed' => new TypedReference('source', ReceiverBenchmarkSource::class),
            'alias' => new Reference('one'),
            'chain' => new Reference('two'),
            'inline' => new Definition(ReceiverBenchmarkSource::class),
            'unshared' => new Reference('fresh'),
        };
        $definition = $builder->register('probe', ReceiverBenchmarkProduct::class)->setArguments([42])->setShared(false)->setPublic(true);
        $method = is_string($target) ? 'create' : 'make';
        if ('configurator' !== $operation) {
            $definition->setFactory([$target, $method]);
        }
        $configured = 'factory' !== $operation;
        if ($configured) {
            $definition->setConfigurator([$target, is_string($target) ? 'configure' : 'apply']);
        }
        $first = $builder->get('probe');
        if (42 !== $first->value || $configured !== $first->configured) {
            throw new LogicException('Wrong initial service.');
        }
        if ('rust' === $mode && function_exists('symfony_rust_runtime_receivers')) {
            $expected = match ($kind) {
                'inline' => true,
                'unshared' => 'fresh',
                default => [is_string($target) ? ReceiverBenchmarkSource::class : $source, $method],
            };
            if ($expected !== symfony_rust_runtime_receivers($builder, $builder->getParameterBag(), [$target, $method], [])) {
                throw new LogicException('Wrong native selection for '.$kind);
            }
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $item = $builder->get('probe');
        }
        $results['receivers '.$operation.' '.$kind] = (hrtime(true) - $start) / $iterations;
        if ($item === $first || 42 !== $item->value || $configured !== $item->configured) {
            throw new LogicException('Unexpected service reuse or configuration.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
