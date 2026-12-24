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

foreach ([PassConfig::class, MergeExtensionConfigurationPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class TimingCompilerPass extends MergeExtensionConfigurationPass
{
    public int $visits = 0;

    public function process(ContainerBuilder $container): void
    {
        ++$this->visits;
    }
}

$results = [];
$phases = [
    PassConfig::TYPE_BEFORE_OPTIMIZATION,
    PassConfig::TYPE_OPTIMIZE,
    PassConfig::TYPE_BEFORE_REMOVING,
    PassConfig::TYPE_REMOVE,
    PassConfig::TYPE_AFTER_REMOVING,
];
$cases = ['default', 'empty', 'single', 'packed', 'one priority', 'all phases', 'ascending', 'descending', 'mixed', 'phase', 'ties', 'wide phase', 'compile', 'batch'];
foreach ($cases as $case) {
    $container = new ContainerBuilder();
    $compiler = $container->getCompiler();
    $config = $compiler->getPassConfig();
    $pass = new TimingCompilerPass();
    if ('default' !== $case) {
        $config->setMergePass($pass);
        $config->setBeforeOptimizationPasses([]);
        $config->setOptimizationPasses([]);
        $config->setBeforeRemovingPasses([]);
        $config->setRemovingPasses([]);
        $config->setAfterRemovingPasses([]);
    }
    $size = match ($case) {
        'default', 'empty' => 0,
        'single', 'phase' => 1,
        'packed' => 8,
        'all phases' => 15,
        'batch', 'wide phase' => 128,
        default => 32,
    };
    for ($i = 0; $i < $size; ++$i) {
        $phase = in_array($case, ['all phases', 'batch', 'compile'], true) ? $phases[$i % 5] : PassConfig::TYPE_OPTIMIZE;
        $priority = match ($case) {
            'packed', 'ascending', 'wide phase' => $i,
            'descending' => -$i,
            'all phases', 'compile' => $i % 3 - 1,
            'mixed', 'batch' => (17 * $i) % 43 - 21,
            'ties' => $i % 3,
            default => 0,
        };
        $config->addPass($pass, $phase, $priority);
    }
    $compile = in_array($case, ['compile', 'batch'], true);
    $onePhase = in_array($case, ['phase', 'ties', 'wide phase'], true);
    $count = max(10, intdiv($iterations, 1 + intdiv($size, 16)));
    $expected = $onePhase ? $config->getOptimizationPasses() : $config->getPasses();
    for ($i = -10; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($compile) {
            $compiler->compile($container);
        } else {
            $actual = $onePhase ? $config->getOptimizationPasses() : $config->getPasses();
        }
    }
    $results['passes '.$case] = (hrtime(true) - $start) / $count;
    if ($compile ? ($count + 10) * ($size + 1) !== $pass->visits : $actual !== $expected) {
        throw new LogicException('Unexpected compiler schedule for '.$case.'.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
