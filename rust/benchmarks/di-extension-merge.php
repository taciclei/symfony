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
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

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

if ('rust' === $mode && !function_exists('symfony_rust_extension_merge')) {
    throw new LogicException('Missing extension merge support.');
}

final class StoreMergeBenchmarkExtension implements ExtensionInterface
{
    public int $calls = 0;

    public function __construct(private bool $override)
    {
    }

    public function getAlias(): string
    {
        return 'store';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        ++$this->calls;
        $container->register('store.product', ArrayObject::class);
        if ($this->override) {
            $container->register('service.0', ArrayObject::class);
            $container->setAlias('alias.0', 'store.product');
        }
    }
}

$results = [];
$pass = new MergeExtensionConfigurationPass();
foreach (['services', 'aliases', 'active', 'overrides'] as $kind) {
    foreach ([8, 32, 128, 1024] as $size) {
        $container = new ContainerBuilder(new ParameterBag());
        $container->setResourceTracking(false);
        for ($i = 0; $i < $size; ++$i) {
            $container->register('service.'.$i, stdClass::class);
            if ('aliases' === $kind || 'overrides' === $kind) {
                $container->setAlias('alias.'.$i, 'service.'.$i);
            }
        }
        $extension = null;
        if ('active' === $kind || 'overrides' === $kind) {
            $container->registerExtension($extension = new StoreMergeBenchmarkExtension('overrides' === $kind));
            $container->loadFromExtension('store', ['option' => true]);
        }
        $definitions = $container->getDefinitions();
        $aliases = $container->getAliases();
        if ('rust' === $mode && [] !== symfony_rust_extension_merge($container, $definitions, $aliases)) {
            throw new LogicException('Unexpected initial restoration plan.');
        }
        $pass->process($container);
        $expected = $definitions;
        if ($extension) {
            $expected['store.product'] = $container->getDefinition('store.product');
        }
        if ($expected !== $container->getDefinitions() || $aliases !== $container->getAliases()) {
            throw new LogicException('Wrong service or alias identity after the first merge.');
        }
        $definitions = $expected;
        unset($expected);
        $count = max(32, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($round = 0; $round < $count; ++$round) {
            $pass->process($container);
        }
        $results['extension merge '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if ($extension && $count + 1 !== $extension->calls) {
            throw new LogicException('The extension did not run on every invocation.');
        }
        if ($definitions !== $container->getDefinitions() || $aliases !== $container->getAliases()) {
            throw new LogicException('Wrong service or alias identity after repeated merges.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
