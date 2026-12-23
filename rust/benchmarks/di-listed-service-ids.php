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

foreach ([Container::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_listed_service_ids')) {
    throw new LogicException('Missing native service ID enumeration.');
}

$results = [];
foreach ([0, 1, 4, 64, 256, 1024] as $size) {
    $cases = $size ? ['builder', 'aliases', 'overlap', 'runtime', 'loaded', 'numeric', 'sparse', 'mixed', 'hidden', 'duplicates'] : ['builder', 'runtime'];
    foreach ($cases as $kind) {
        $builder = !in_array($kind, ['runtime', 'loaded', 'numeric', 'duplicates'], true);
        $container = $builder ? new ContainerBuilder() : new Container();
        $maps = ['fileMap' => [], 'methodMap' => [], 'aliases' => [], 'services' => []];
        for ($i = 0; $i < $size; ++$i) {
            $id = 'numeric' === $kind ? $i - 1 : ('hidden' === $kind ? '.hidden.' : 'service.').$i;
            if ($builder) {
                if ('aliases' === $kind || ('mixed' === $kind && 0 === $i % 2)) {
                    $container->setAlias($id, 'target');
                } else {
                    $container->register($id, stdClass::class);
                }
                if ('sparse' === $kind && 1 === $i % 3) {
                    $container->removeDefinition($id);
                } elseif ('overlap' === $kind) {
                    $maps['services'][$id] = new stdClass();
                } elseif ('mixed' === $kind) {
                    $maps['methodMap']['factory.'.$i] = 'createService';
                }
            } else {
                $maps['methodMap'][$id] = 'createService';
                if ('loaded' === $kind || 'duplicates' === $kind) {
                    $maps['services'][$id] = new stdClass();
                }
                if ('duplicates' === $kind) {
                    $maps['fileMap'][$id] = 'factory.php';
                    $maps['aliases'][$id] = 'target';
                }
            }
        }

        $keys = ['service_container'];
        foreach ($maps as $property => $values) {
            (new ReflectionProperty(Container::class, $property))->setValue($container, $values);
            $keys = array_merge($keys, array_keys($values));
        }
        $expected = array_map('strval', array_unique($keys));
        if ($builder) {
            $expected = array_map('strval', array_unique(array_merge(array_keys($container->getDefinitions()), array_keys($container->getAliases()), $expected)));
        }
        if ($expected !== $container->getServiceIds()) {
            throw new LogicException('Unexpected initial service list.');
        }

        $count = max(32, intdiv($iterations, max(1, $size)));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = $container->getServiceIds();
        }
        $elapsed = hrtime(true) - $start;
        if ($expected !== $actual) {
            throw new LogicException('Unexpected service order or duplicate position after '.$kind);
        }
        $results['listed IDs '.$kind.' '.$size] = $elapsed / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
