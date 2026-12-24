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
use Symfony\Component\DependencyInjection\Parameter;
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

if ('rust' === $mode && !function_exists('symfony_rust_runtime_resolution')) {
    throw new LogicException('Missing runtime resolution support.');
}

$builder = new ContainerBuilder();
$builder->set('shared', $service = new stdClass());
$builder->setParameter('label', 'value');
$reference = new Reference('shared');
$parameter = new Parameter('label');
$deferred = new class('shared') extends Reference {
    public int $calls = 0;

    public function __toString(): string
    {
        ++$this->calls;

        return parent::__toString();
    }
};

$results = [];
foreach (['literal', 'nested', 'mixed', 'shared', 'parameters', 'deferred'] as $kind) {
    foreach ([1, 8, 64, 512] as $size) {
        $arguments = array_fill(0, $size, match ($kind) {
            'nested' => ['name' => 'value', 'options' => [false, 1, null]],
            'shared' => $reference,
            'parameters' => $parameter,
            default => 'value',
        });
        $expected = match ($kind) {
            'shared' => array_fill(0, $size, $service),
            'parameters' => array_fill(0, $size, 'value'),
            default => $arguments,
        };
        if ('mixed' === $kind || 'deferred' === $kind) {
            $arguments['service'] = 'mixed' === $kind ? $reference : $deferred;
            $expected['service'] = $service;
        }
        if ($expected !== $builder->resolveServices($arguments)) {
            throw new LogicException('Unexpected resolved arguments.');
        }
        if ('rust' === $mode && 'deferred' !== $kind) {
            $plan = symfony_rust_runtime_resolution($builder, $arguments, []);
            if (($expected === $arguments ? true : [$expected]) !== $plan) {
                throw new LogicException('Unexpected native resolution plan.');
            }
        }
        $calls = $deferred->calls;
        $count = max(32, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $values = $builder->resolveServices($arguments);
        }
        $results['runtime resolution '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if ($expected !== $values || $deferred->calls - $calls !== ('deferred' === $kind ? $count : 0)) {
            throw new LogicException('Unexpected service identity or callback count.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
