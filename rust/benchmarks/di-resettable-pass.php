<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ResettableServicePass;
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

foreach ([ResettableServicePass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_reset_methods')) {
    throw new LogicException('Missing native reset method compiler.');
}

$results = [];
foreach ([1, 4, 64, 256, 1024] as $size) {
    foreach (['shared', 'optional', 'shutdown', 'multi', 'full', 'unshared', 'mixed', 'sparse'] as $kind) {
        $builder = new ContainerBuilder();
        $resetter = $builder->register('services_resetter')->setArguments([null, []]);
        $tracked = $expected = $instances = [];
        $width = 'full' === $kind || 'multi' === $kind ? 5 : 1;
        for ($i = 0; $i < $size; ++$i) {
            $id = 's.'.$i;
            $definition = $builder->register($id, stdClass::class);
            if ('sparse' === $kind && $i % 8) {
                continue;
            }
            $shared = 'unshared' !== $kind && ('mixed' !== $kind || 0 === $i % 2);
            if (!$shared) {
                $tracked[$id] = $definition->setShared(false);
            }
            for ($j = 0; $j < $width; ++$j) {
                $prefix = 'optional' === $kind || ('full' === $kind && $j % 2);
                $name = 'reset'.$j;
                $row = ['method' => $prefix ? '?'.$name : $name];
                if ('shutdown' === $kind || 'full' === $kind) {
                    $row['on_shutdown'] = $i % 2 ? 'flag' : 'only';
                }
                if ('full' === $kind) {
                    $row['on_invalid'] = 'ignore';
                }
                $definition->addTag('kernel.reset', $row);
                $method = [$name, $prefix || 'full' === $kind, $row['on_shutdown'] ?? null];
                if ($shared) {
                    $expected[$id][] = $method;
                } else {
                    $instances[$id][] = ['method' => $method];
                }
            }
        }

        $pass = new ResettableServicePass();
        $pass->process($builder);
        $count = max(12, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($tracked as $definition) {
                $definition->clearTag('container.tracked_for_reset');
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
        }

        if ($expected !== $resetter->getArgument(1) || array_keys($expected) !== array_keys($resetter->getArgument(0)->getValues())) {
            throw new LogicException('Unexpected shared methods for '.$kind);
        }
        foreach ($tracked as $id => $definition) {
            if ($instances[$id] !== $definition->getTag('container.tracked_for_reset')) {
                throw new LogicException('Unexpected tracked methods for '.$kind);
            }
        }
        $results[$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
