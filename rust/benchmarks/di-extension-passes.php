<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ExtensionCompilerPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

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
foreach ([ExtensionCompilerPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_extension_passes')) {
    throw new LogicException('Missing extension pass support.');
}

class BundlePassBenchmarkExtension extends Extension
{
    public int $calls = 0;

    public function __construct(private int $id)
    {
    }

    public function getAlias(): string
    {
        return 'bundle.'.$this->id;
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function process(ContainerBuilder $container): void
    {
        ++$this->calls;
    }
}

final class BundlePassBenchmarkAction extends BundlePassBenchmarkExtension implements CompilerPassInterface
{
}

$results = [];
$pass = new ExtensionCompilerPass();
foreach (['empty', 'plain', 'automatic', 'scheduled', 'mixed', 'duplicate', 'distant'] as $kind) {
    foreach ('empty' === $kind ? [0] : [1, 8, 64, 256] as $size) {
        $container = new ContainerBuilder();
        $config = $container->getCompilerPassConfig();
        $padding = [];
        if ('distant' === $kind) {
            for ($i = 0; $i < 4096; ++$i) {
                $padding[] = new stdClass();
            }
        }
        $mask = '';
        for ($i = 0; $i < $size; ++$i) {
            $active = 'plain' !== $kind && ('mixed' !== $kind || 1 !== $i % 3);
            $scheduled = match ($kind) {
                'scheduled', 'duplicate' => true,
                'mixed' => 2 === $i % 3,
                'distant' => 0 === $i % 2,
                default => false,
            };
            $extension = $active ? new BundlePassBenchmarkAction($i) : new BundlePassBenchmarkExtension($i);
            $container->registerExtension($extension);
            if ($scheduled) {
                $config->addPass($extension);
                if ('duplicate' === $kind) {
                    $config->addPass($extension, PassConfig::TYPE_AFTER_REMOVING, -500);
                }
            }
            $mask .= $active && !$scheduled ? '1' : '0';
        }

        $passes = $config->getPasses();
        if ('rust' === $mode && symfony_rust_extension_passes($container) !== (str_contains($mask, '1') ? [$passes, $mask] : [])) {
            throw new LogicException('Unexpected native extension plan.');
        }
        unset($passes);
        $count = max(32, intdiv($iterations, max(1, $size)));
        $start = hrtime(true);
        for ($round = 0; $round < $count; ++$round) {
            $pass->process($container);
        }
        $results['extension pass '.$kind.' '.$size] = (hrtime(true) - $start) / $count;

        $index = 0;
        foreach ($container->getExtensions() as $extension) {
            if ($extension->calls !== ($mask[$index++] ? $count : 0)) {
                throw new LogicException('Incorrect extension call count.');
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
