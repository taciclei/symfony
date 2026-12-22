<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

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

foreach ([Container::class, ContainerBuilder::class, PhpDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$builder = new ContainerBuilder();
for ($i = 0; $i < 64; ++$i) {
    $builder->register('App\\Catalog'.$i.'\\Book'.($i % 8), stdClass::class)->setPublic(true);
}
$builder->compile();
$dumper = new PhpDumper($builder);
$init = new ReflectionMethod($dumper, 'initializeMethodNamesMap');
$method = new ReflectionMethod($dumper, 'generateMethodName');
$local = new ReflectionMethod($dumper, 'getNextVariableName');
$counter = new ReflectionProperty($dumper, 'variableCount');
foreach (['plain', 'controllers', 'collisions', 'locals', 'long', 'reserved', 'single', 'split'] as $case) {
    $ids = [];
    for ($i = 0; $i < 64; ++$i) {
        $ids[] = match ($case) {
            'controllers' => 'App\\Catalog\\Book'.$i.'Controller',
            'collisions' => 'App\\Catalog'.$i.'\\Book',
            default => 'app.shop_page.'.$i,
        };
    }
    $startAt = match ($case) {
        'long' => 50000,
        'reserved' => 685171,
        default => 0,
    };
    $options = ['class' => 'BenchmarkContainer', 'build_time' => 1234567890, 'as_files' => 'split' === $case, 'inline_factories' => false];
    $count = match ($case) {
        'split', 'single' => max(1, (int) ($iterations / 64)),
        'collisions' => max(1, (int) ($iterations / 4)),
        default => $iterations,
    };
    $operation = match ($case) {
        'split', 'single' => static fn () => $dumper->dump($options),
        'locals', 'long', 'reserved' => static function () use ($counter, $dumper, $startAt, $local) {
            $counter->setValue($dumper, $startAt);
            for ($i = 0; $i < 64; ++$i) {
                $name = $local->invoke($dumper);
            }

            return $name;
        },
        default => static function () use ($init, $dumper, $ids, $method) {
            $init->invoke($dumper, Container::class);
            foreach ($ids as $id) {
                $name = $method->invoke($dumper, $id);
            }

            return $name;
        },
    };
    $expected = $operation();
    if (!match ($case) {
        'plain' => 'getApp_ShopPage_63Service' === $expected,
        'controllers' => 'getBook63ControllerService' === $expected,
        'collisions' => 'getBook64Service' === $expected,
        'split' => is_array($expected) && in_array('getBook08Service.php', array_map('basename', array_keys($expected)), true),
        'single' => is_string($expected) && str_contains($expected, 'function getBook08Service('),
        default => is_string($expected) && '' !== $expected,
    }) {
        throw new LogicException('Unexpected dumper output for '.$case.'.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $found = $operation();
    }
    $elapsed = hrtime(true) - $start;
    if ($expected !== $found) {
        throw new LogicException('Unstable output for '.$case.'.');
    }
    $results['dumper '.$case] = $elapsed / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
