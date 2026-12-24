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
$read = new ReflectionMethod($dumper, 'getServiceAccessor');
$field = new ReflectionProperty(ContainerBuilder::class, 'definitions');
$definition = new Definition();
foreach ([
    'public' => 'page',
    'private' => 'catalog',
    'zero' => '0',
    'numeric' => '-12',
    'leading' => '003',
    'namespaced' => 'Shop\Catalog\Page',
    'quote' => "shop's",
    'binary' => "a\xFFb",
    'empty' => '',
    'short' => str_repeat('s', 32),
    'medium' => str_repeat('m', 128),
    'large' => str_repeat('l', 2048),
] as $case => $id) {
    $definition->setPublic(0 === count($results) % 2);
    $field->setValue($builder, [$id => $definition]);
    $expected = '$container->'.($definition->isPublic() ? 'services' : 'privates').'['.var_export($id, true).']';
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $read->invoke($dumper, $id)) {
            throw new LogicException('Unexpected service slot for '.$case);
        }
    }
    if ('rust' === $mode && $expected !== symfony_rust_service_accessor($dumper, $id, true)) {
        throw new LogicException('Missing native service slot for '.$case);
    }
    $count = max(500, 8 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $read->invoke($dumper, $id);
    }
    $results['slot '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable service slot for '.$case);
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
        $results['slot '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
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
        $results['slot pairs '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable circular services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
