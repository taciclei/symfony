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

if ('rust' === $mode && !function_exists('symfony_rust_dumper_text')) {
    throw new LogicException('Missing text planner.');
}

$builder = new ContainerBuilder();
$builder->setParameter('label', 'shop');
$builder->setParameter('count', 12);
$builder->compile();
$cases = [
    'short' => 'item',
    'empty' => '',
    'method' => 'getIterator',
    'class' => 'App\Shop\ProductEntryController',
    'multiline' => "order\nline",
    'path' => '/srv/shop/cache/etc/shop.php',
    'binary' => "a\0\xfe\x01",
    'whole' => '%label%',
    'suffix' => 'abc%label%',
    'embedded' => 'q%count%x',
    'escaped' => 'a%%b',
    'mixed' => 'abc%%def%%ghi%label%',
    'percent' => '%',
    'prefix' => '%label%m',
    'long' => str_repeat('abcdefgh', 256),
    'numeric' => '123',
];
$run = function (string $value, int $count): array {
    $expected = $this->dumpValue($value);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $this->dumpValue($value);
    }
    $elapsed = hrtime(true) - $start;
    if ($actual !== $expected || '' === $actual) {
        throw new LogicException('Inconsistent text export.');
    }

    return [$elapsed / $count, $actual];
};
$results = [];
foreach ([false, true] as $relative) {
    $dumper = new PhpDumper($builder);
    $dumper->dump(['class' => 'CatalogText', 'build_time' => 1234567890]);
    if ($relative) {
        // dump() clears the directory pattern before returning.
        (new ReflectionProperty($dumper, 'targetDirRegex'))->setValue($dumper, '#(^|file://|[:;, \|\r\n])/srv(/shop(/cache)?)?#');
        (new ReflectionProperty($dumper, 'targetDirMaxMatches'))->setValue($dumper, 2);
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, false);
    }
    $measure = $run->bindTo($dumper, $dumper);
    foreach ($cases as $key => $value) {
        [$elapsed, $actual] = $measure($value, $iterations);
        if ('path' === $key && $relative !== str_contains($actual, '__DIR__')) {
            throw new LogicException('Unexpected directory substitution.');
        }
        if (('whole' === $key && "'shop'" !== $actual) || ('escaped' === $key && "'a%b'" !== $actual)) {
            throw new LogicException('Incorrect interpolation.');
        }
        $results[($relative ? 'relative' : 'text').' '.$key] = $elapsed;
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    $builder->setParameter('label', 'shop');
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('catalog.'.$i, ArrayObject::class)
            ->setPublic(true)
            ->setArguments([['name' => '%label% item '.$i, 'location' => __DIR__.'/data/'.$i, 'amount' => '50%%%%']]);
    }
    $builder->compile();
    foreach ([false, true] as $relative) {
        foreach (['single', 'split'] as $layout) {
            $options = ['class' => 'CatalogCache', 'build_time' => 1234567890, 'file' => $relative ? __FILE__ : null, 'as_files' => 'split' === $layout, 'inline_factories' => false];
            $expected = (new PhpDumper($builder))->dump($options);
            $count = max(3, intdiv($iterations, 4 * $size));
            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = (new PhpDumper($builder))->dump($options);
            }
            $results[($relative ? 'relative' : 'text').' dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
            if ($expected !== $actual || $size !== substr_count(serialize($actual), 'shop item ')) {
                throw new LogicException('Unexpected catalog output.');
            }
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
