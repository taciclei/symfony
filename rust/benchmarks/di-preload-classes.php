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

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
(new ReflectionProperty($dumper, 'preloadTags'))->setValue($dumper, ['load']);
$classes = new ReflectionMethod($dumper, 'getClasses');
$item = new Definition('Shop\Item');
$tagged = (new Definition('\\Item\\'))->addTag('load', ['class' => '\\Tag\\'])->addTag('load', ['class' => 'Item'])->setFactory(['\\Maker\\', 'make']);
$raw = new Definition('Product');
(new ReflectionProperty(Definition::class, 'factory'))->setValue($raw, '\\Factory\\::create::again');
$cases = [
    'empty' => [new Definition(), []],
    'class' => [$item, ['Shop\Item']],
    'factory' => [(clone $item)->setFactory(['Maker', 'create']), ['Shop\Item', 'Maker']],
    'reference' => [(clone $item)->setFactory(new Reference('factory')), ['Shop\Item']],
    'string' => [$raw, ['Product', 'Factory']],
    'tags' => [$tagged, ['Tag', 'Item', 'Item', 'Maker']],
    'nested' => [(clone $item)->setFactory($tagged), ['Shop\Item', 'Tag', 'Item', 'Item', 'Maker']],
];

$results = [];
foreach ($cases as $case => [$definition, $expected]) {
    if ($expected !== $classes->invoke($dumper, $definition, 'item')) {
        throw new LogicException('Unexpected class list for '.$case);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $found = $classes->invoke($dumper, $definition, 'item');
    }
    $results['preload '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $found) {
        throw new LogicException('Unstable class list for '.$case);
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('item.'.$i, stdClass::class)->setPublic(true)->addTag('load', ['class' => DateTimeImmutable::class]);
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['class' => 'ShopCache', 'build_time' => 1234567890, 'as_files' => 'split' === $layout, 'inline_factories' => false, 'preload_tags' => ['load', 'skip']];
        $expected = (new PhpDumper($builder))->dump($options);
        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['preload dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($expected !== $found) {
            throw new LogicException('Unstable dump for '.$layout);
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
