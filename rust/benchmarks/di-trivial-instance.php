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

final class CatalogItem
{
    public function __construct(public int $price = 0, public bool $taxed = false, public array $fees = [])
    {
    }

    public function configure(): void
    {
    }
}

final readonly class CatalogPage
{
    public function __construct(public CatalogItem $item)
    {
    }
}

$results = [];
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$inline = (new ReflectionMethod($dumper, 'isTrivialInstance'))->getClosure($dumper);
foreach ([
    'empty' => [new Definition(CatalogItem::class), true],
    'setup' => [(new Definition(CatalogItem::class))->addMethodCall('configure'), false],
    'numeric' => [new Definition(CatalogItem::class, [42, true]), true],
    'nested' => [new Definition(CatalogItem::class, [2, false, [1, 2, 3]]), true],
    'limit' => [new Definition(CatalogItem::class, [0, 0, 0, 0]), false],
    'errors' => [(new Definition(CatalogItem::class))->addError('invalid'), true],
] as $case => [$definition, $expected]) {
    if ($inline($definition) !== $expected) {
        throw new LogicException('Unexpected constructor decision for '.$case);
    }
    if ('rust' === $mode && (null === $native = symfony_rust_trivial_instance($definition) || (bool) $native !== $expected)) {
        throw new LogicException('Missing native decision for '.$case);
    }
    $count = max(5000, 24 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $found = $inline($definition);
    }
    $results['constructor '.$case] = (hrtime(true) - $start) / $count;
    if ($found !== $expected) {
        throw new LogicException('Unstable constructor decision for '.$case);
    }
}

foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $id = 'item.'.$i;
        $arguments = match ($i % 3) {
            0 => [42, true, [1, 2, 3]],
            1 => [],
            2 => [0, false],
        };
        $definition = $builder->register($id, CatalogItem::class)->setArguments($arguments);
        if (4 === $i % 5) {
            $definition->addMethodCall('configure');
        }
        foreach (['show', 'list'] as $page) {
            $builder->register($page.'.'.$i, CatalogPage::class)->setPublic(true)->setArguments([new Reference($id)]);
        }
    }
    $builder->compile();

    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (2 !== substr_count($code, "privates['item.0'] ??= new \\CatalogItem(42, true, [1, 2, 3])")
            || 2 * $size !== substr_count($code, 'new \CatalogPage(')
            || intdiv($size, 5) !== substr_count($code, '->configure();')
        ) {
            throw new LogicException('Invalid controller dependencies.');
        }

        $count = max(2, intdiv($iterations, 8 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['constructor '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable controller dump for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
