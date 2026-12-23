<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

if ('rust' === $mode && !function_exists('symfony_rust_runtime_locators')) {
    throw new LogicException('Missing native locator support.');
}

$builder = new ContainerBuilder();
$builder->set('item', $item = new stdClass());
$results = [];
foreach (['named', 'numeric', 'typed', 'mixed', 'sparse', 'literal'] as $kind) {
    foreach ([1, 8, 64, 256] as $size) {
        $values = $refs = $types = [];
        for ($i = 0; $i < $size; ++$i) {
            $key = match ($kind) {
                'numeric' => $i,
                'sparse' => 3 * $i + 2,
                default => 'key'.$i,
            };
            $typed = 'typed' === $kind || ('mixed' === $kind && 0 === $i % 2);
            $value = $typed ? new TypedReference('item', stdClass::class) : ('literal' === $kind ? $i : new Reference('item'));
            $values[$key] = $value;
            $refs[$key] = [$value, null];
            $types[$key] = $typed ? stdClass::class : '?';
        }
        $argument = new ServiceLocatorArgument($values);
        $initial = $builder->resolveServices($argument);
        if ($types !== $initial->getProvidedServices() || $size !== count($initial)) {
            throw new LogicException('Invalid locator metadata.');
        }
        if ('rust' === $mode && [$refs, $types] !== symfony_rust_runtime_locators($values)) {
            throw new LogicException('Unexpected native locator rows.');
        }

        $runs = max(32, intdiv($iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $runs; ++$i) {
            $locator = $builder->resolveServices($argument);
        }
        $results['runtime locator '.$kind.' '.$size] = (hrtime(true) - $start) / $runs;
        if ($locator === $initial || $types !== $locator->getProvidedServices()
            || ('literal' === $kind ? $size - 1 : $item) !== $locator->get((string) array_key_last($values))) {
            throw new LogicException('Invalid locator after construction.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
