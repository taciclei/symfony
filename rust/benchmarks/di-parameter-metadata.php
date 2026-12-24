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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([ContainerBuilder::class, MergeExtensionConfigurationPass::class, PhpDumper::class] as $class) {
    if (PhpDumper::class !== $class && $preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_parameter_metadata')) {
    throw new LogicException('Missing native parameter metadata.');
}

$deprecated = Closure::bind(static fn ($d) => $d->addDeprecatedParameters(), null, PhpDumper::class);
$required = Closure::bind(static fn ($d) => $d->addNonEmptyParameters(), null, PhpDumper::class);
$results = [];
foreach (['plain', 'escaped', 'binary'] as $kind) {
    foreach ([1, 8, 64] as $size) {
        foreach (['ordered', 'reversed'] as $order) {
            $builder = new ContainerBuilder();
            for ($i = 0; $i < $size; ++$i) {
                $key = sprintf('item.%03d', 'ordered' === $order ? $i : $size - 1 - $i);
                $message = match ($kind) {
                    'plain' => 'Please update parameter "%s".',
                    'escaped' => "Shop\\Owner's parameter \"%s\".",
                    'binary' => "Update %s\nvia\0config.",
                };
                $builder->setParameter($key, 'product');
                $builder->deprecateParameter($key, 'vendor/catalog', '1.2', $message);
                $builder->parameterCannotBeEmpty($key, $message);
            }
            $builder->compile();
            $dumper = new PhpDumper($builder);
            foreach (['deprecated' => $deprecated, 'required' => $required] as $type => $render) {
                $expected = $render($dumper);
                if ('rust' === $mode) {
                    $bag = $builder->getParameterBag();
                    $values = 'deprecated' === $type ? $bag->allDeprecated() : $bag->allNonEmpty();
                    $rows = symfony_rust_parameter_metadata($values, 'deprecated' === $type, 2);
                    if (!is_string($rows) || '' === $rows || !str_contains($expected, $rows)) {
                        throw new LogicException('Unexpected native rows for '.$kind);
                    }
                }
                $count = max(1, intdiv($iterations, $size));
                $start = hrtime(true);
                for ($i = 0; $i < $count; ++$i) {
                    $code = $render($dumper);
                }
                $results['parameter '.$type.' '.$kind.' '.$size.' '.$order] = (hrtime(true) - $start) / $count;
                if ($expected !== $code || !str_contains($code, "'item.000' => ")) {
                    throw new LogicException('Unexpected parameter metadata.');
                }
            }
        }
    }
}

foreach ([1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    for ($i = $size - 1; $i >= 0; --$i) {
        $key = 'item.'.$i;
        $container->setParameter($key, 'product');
        $container->deprecateParameter($key, 'vendor/catalog', '1.2');
        $container->parameterCannotBeEmpty($key, 'Please supply a value for "%s".');
    }
    $container->register('controller', stdClass::class)->setPublic(true);
    $container->compile();
    $count = max(1, intdiv($iterations, 32 + 4 * $size));
    foreach (['single', 'files'] as $layout) {
        $options = ['as_files' => 'files' === $layout, 'debug' => false, 'build_time' => 1];
        $expected = (new PhpDumper($container))->dump($options);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = (new PhpDumper($container))->dump($options);
        }
        $results['container dump '.$size.' '.$layout] = (hrtime(true) - $start) / $count;
        $source = implode('', (array) $code);
        if ($expected !== $code || !str_contains($source, 'private const DEPRECATED_PARAMETERS') || !str_contains($source, 'private const NONEMPTY_PARAMETERS')) {
            throw new LogicException('Missing parameter metadata.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
