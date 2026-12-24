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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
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

foreach ([Container::class, ContainerBuilder::class, PhpDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['class' => 'CompiledShop', 'build_time' => 1234567890]);
$emit = new ReflectionMethod($dumper, 'addService');
$field = new ReflectionProperty(ContainerBuilder::class, 'definitions');
foreach ([
    'public' => 'page',
    'private' => 'catalog',
    'zero' => '0',
    'numeric' => '-12',
    'leading' => '003',
    'namespaced' => 'Shop\Catalog\Page',
    'quote' => "shop's",
    'binary' => "a\xFFb",
    'line' => 'shop.line',
    'short' => str_repeat('s', 32),
    'medium' => str_repeat('m', 128),
    'large' => str_repeat('l', 2048),
] as $case => $id) {
    $definition = (new Definition(stdClass::class))->setShared(false)->setPublic(0 === count($results) % 2);
    $fields = match ($case) {
        'public', 'private' => 0,
        'short', 'medium', 'large' => 12,
        default => 1,
    };
    for ($i = 0; $i < $fields; ++$i) {
        $definition->setProperty('line'.$i, 'book'.$i);
    }
    $field->setValue($builder, [$id => $definition]);
    $slot = '$container->factories'.($definition->isPublic() ? '' : "['service_container']").'['.var_export($id, true).']';
    $expected = $emit->invoke($dumper, $id, $definition);
    if (2 !== substr_count($expected[1], $slot)
        || !str_contains($expected[1], $slot.' = function ($container) {')
        || !str_contains($expected[1], 'return '.$slot.'($container);')
        || ('rust' === $mode && $slot !== symfony_rust_unshared_factory($definition, $id, true))
    ) {
        throw new LogicException('Unexpected factory for '.$case);
    }
    $count = max(50, $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $emit->invoke($dumper, $id, $definition);
    }
    $results['factory '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable factory for '.$case);
    }
}

foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $id = 'catalog.item.'.$i;
        $service = match ($i % 4) {
            0 => $builder->register($id, '\\'.stdClass::class),
            1 => $builder->register($id, Parameter::class)->setArguments(['item.name']),
            2 => $builder->register($id, DateTimeImmutable::class)->setFactory(['\\'.DateTimeImmutable::class, 'createFromFormat'])->setArguments(['Y-m-d', '2025-01-01']),
            3 => $builder->register($id, '\\'.Parameter::class)->setArguments(['item.price']),
        };
        $service->setPublic(true);
    }
    $builder->compile();

    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (intdiv($size + 3, 4) !== substr_count($code, 'new \stdClass()')
            || intdiv($size, 2) !== substr_count($code, 'new \\'.Parameter::class.'(')
            || intdiv($size, 4) !== substr_count($code, '\DateTimeImmutable::createFromFormat(')
        ) {
            throw new LogicException('Invalid class references in generated code.');
        }

        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['factory '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable class references for '.$layout);
        }
    }
}

final class Line
{
    public function prepare(int $price): void
    {
    }
}

final class Page
{
    public function __construct(public Line $line)
    {
    }
}

foreach ([4, 64] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size / 2; ++$i) {
        $id = 'shop.line.'.$i;
        $builder->register($id, Line::class)->setShared(false)->addTag('container.do_not_inline')->addMethodCall('prepare', [$i]);
        $builder->register('shop.page.'.$i, Page::class)->setShared(false)->setPublic(true)->setArguments([new Reference($id)]);
    }
    $builder->compile();

    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if ($size !== substr_count($code, ' = function ($container) {')
            || $size !== substr_count($code, 'return $container->factories[')
            || intdiv($size, 2) !== substr_count($code, "return \$container->factories['service_container'][")
        ) {
            throw new LogicException('Invalid unshared services.');
        }

        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['factory pairs '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable unshared services for '.$layout);
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
