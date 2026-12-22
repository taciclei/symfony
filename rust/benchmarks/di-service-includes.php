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
foreach ([0, 1, 4, 64, 256] as $size) {
    $files = $seen = [];
    for ($i = 0; $i < $size; ++$i) {
        $file = "__DIR__.'/Item".(0 === $i % 5 ? 0 : $i).".php'";
        $files['Shop\Item'.$i] = $file;
        if (1 === $i % 3) {
            $seen[$file] = true;
        }
    }
    foreach (['service', 'inline_proxy', 'hot_proxy'] as $layout) {
        $expected = renderIncludes($files, $seen, $layout, false);
        $native = 'rust' === $mode;
        if ($native && !function_exists('symfony_rust_service_includes')) {
            throw new LogicException('Missing include writer.');
        }
        $count = max(32, intdiv($iterations, max(1, $size)));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = renderIncludes($files, $seen, $layout, $native);
        }
        $results['includes '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($expected !== $actual) {
            throw new LogicException('Unexpected generated includes or file keys.');
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $service = $builder->register('shop.item.'.$i, IncludedItem::class)->setPublic(true);
        if (0 === $i % 4) {
            $service->addTag('container.hot_path');
        }
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['class' => 'ShopCache', 'build_time' => 1234567890, 'file' => __FILE__, 'as_files' => 'split' === $layout, 'inline_factories' => false, 'inline_class_loader' => true];
        $expected = (new PhpDumper($builder))->dump($options);
        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = (new PhpDumper($builder))->dump($options);
        }
        $results['includes dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($expected !== $actual || !str_contains(serialize($actual), "di-service-includes.php';")) {
            throw new LogicException('Unexpected service file in '.$layout);
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";

function renderIncludes(array $files, array $seen, string $layout, bool $native): array
{
    if ($native) {
        $result = symfony_rust_service_includes($files, $seen, $layout);
        if (null === $result) {
            throw new LogicException('Unexpected delegation.');
        }
        if (is_string($result)) {
            return [$result, $seen];
        }
        if ('inline_proxy' !== $layout || !$seen) {
            return $result;
        }
        $seen += $result[1];

        return [$result[0], $seen];
    }

    $code = '';
    if ('hot_proxy' === $layout) {
        foreach ($files as $file) {
            if (!isset($seen[$file])) {
                $seen[$file] = true;
                $code .= sprintf("\n            include_once %s;", $file);
            }
        }
        $code .= "\n            include_once __DIR__.'/proxy-classes.php';";
        $code = sprintf("\n        \$this->privates['service_container'] = static function (\$container) {%s\n        };\n", $code);
    } elseif ('inline_proxy' === $layout) {
        foreach (array_diff_key(array_flip($files), $seen) as $file => $class) {
            $seen[$file] = true;
            $code .= sprintf("include_once %s;\n", $file);
        }
    } else {
        foreach (array_diff_key(array_flip($files), $seen) as $file => $class) {
            $code .= sprintf("        include_once %s;\n", $file);
        }
    }

    return [$code, $seen];
}

final class IncludedItem
{
}
