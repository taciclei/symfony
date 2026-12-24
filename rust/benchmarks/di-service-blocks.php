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
$builder->register('main', stdClass::class)->setPublic(true)->setSynthetic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$wrap = new ReflectionMethod($dumper, 'wrapServiceConditionals');
$args = [new Reference('main', Container::IGNORE_ON_UNINITIALIZED_REFERENCE)];
$line = '        $instance->load($catalog);'."\n";
foreach ([
    'empty' => '',
    'zero' => '0',
    'plain' => 'a',
    'blank' => "\n\n",
    'binary' => "\xFF\0\n0\n",
    'return' => "0\r\n",
    'two' => $line.$line,
    'four' => str_repeat($line, 4),
    'eight' => str_repeat($line, 8),
    'mixed' => str_repeat("\n0\n".$line, 8),
    'medium' => str_repeat($line, 32),
    'large' => str_repeat($line, 256),
] as $case => $source) {
    $body = implode("\n", array_map(static fn ($line) => $line ? '    '.$line : $line, explode("\n", $source)));
    $expected = "        if (isset(\$container->services['main'])) {\n".$body."        }\n";
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $wrap->invoke($dumper, $args, $source)) {
            throw new LogicException('Unexpected service block for '.$case);
        }
    }
    if ('rust' === $mode && $body !== symfony_rust_service_block($source, true)) {
        throw new LogicException('Missing native block for '.$case);
    }
    $count = max(500, 4 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $wrap->invoke($dumper, $args, $source);
    }
    $results['wrap '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable service block for '.$case);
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
        $results['wrap '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable class references for '.$layout);
        }
    }
}
final class CyclePage
{
    private int $revision;
    private self $other;

    public function withRevision(int $revision): self
    {
        $copy = clone $this;
        $copy->revision = $revision;

        return $copy;
    }

    public function link(self $other): void
    {
        $this->other = $other;
    }
}

foreach ([4, 64] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('page.'.$i, CyclePage::class)->setPublic(true)
            ->addMethodCall('withRevision', [1], true)
            ->addMethodCall('withRevision', [2], true)
            ->addMethodCall('link', [new Reference('page.'.($i ^ 1))]);
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if ($size !== substr_count($code, ' = $instance = $instance->withRevision(2);') || $size !== substr_count($code, "\n            unset(\$container->services[")) {
            throw new LogicException('Missing circular service.');
        }

        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['wrap pairs '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable circular services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
