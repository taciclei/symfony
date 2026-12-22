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
use Symfony\Component\DependencyInjection\TypedReference;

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
// Invoke the method with its ordinary namespace cache.
$method = new ReflectionMethod($dumper, 'addServiceMethodCalls');
$emit = static fn ($definition, $variable, $id) => $method->invoke($dumper, $definition, $variable, $id);
$main = "(\$container->services['main'] ?? \$container->get('main', 1))";
$assign = '$instance = $instance->';
$plain = '$instance->';
$public = "\$container->services['page'] = ".$assign;
$private = "\$container->privates['page'] = ".$assign;
foreach ([
    'setter' => [[['init', []]], $plain.'init();'],
    'public' => [[['copy', [], true]], $public.'copy();'],
    'private' => [[['copy', [], true]], $private.'copy();'],
    'quote' => [[['copy', [], true]], "\$container->services['it\\'s'] = ".$assign.'copy();'],
    'named' => [[['set', ['active' => true], true]], $public.'set(active: true);'],
    'shared' => [[['link', [new Reference('main')]]], $plain.'link('.$main.');'],
    'typed' => [[['copy', [new TypedReference('main', stdClass::class)], true]], $public.'copy('.$main.');'],
    'values' => [[['copy', [42, null, false], true]], $public.'copy(42, NULL, false);'],
    'nested' => [[['copy', [[1, [2, 3]]], true]], $public.'copy([1, [2, 3]]);'],
    'twice' => [[['copy', [1], true], ['copy', [2], true]], $assign."copy(1);\n        ".$public.'copy(2);'],
    'next' => [[['copy', [], true], ['init', []]], $public."copy();\n        ".$plain.'init();'],
    'cycle' => [[['copy', [1], true], ['copy', [2], true], ['link', [new Reference('main')]]], $assign."copy(1);\n        ".$public."copy(2);\n        ".$plain.'link('.$main.');'],
] as $case => [$calls, $expression]) {
    $id = 'quote' === $case ? "it's" : 'page';
    $definition = (new Definition())->setPublic('private' !== $case)->setMethodCalls($calls);
    $expected = '        '.$expression."\n";
    for ($i = 0; $i < 3; ++$i) {
        if ($expected !== $emit($definition, 'instance', $id)) {
            throw new LogicException('Unexpected service assignment for '.$case);
        }
    }
    $shared = !in_array($case, ['setter', 'shared'], true);
    if ('rust' === $mode && [$expected, $shared] !== symfony_rust_circular_methods($dumper, $definition->getMethodCalls(), $definition, $id, 255)) {
        throw new LogicException('Missing native service assignment for '.$case);
    }
    $count = max(500, 4 * $iterations);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $actual = $emit($definition, 'instance', $id);
    }
    $results['loop '.$case] = (hrtime(true) - $start) / $count;
    if ($actual !== $expected) {
        throw new LogicException('Unstable service assignment for '.$case);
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
        $results['loop '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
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
        if ($size !== substr_count($code, ' = $instance = $instance->withRevision(2);') || $size !== substr_count($code, 'unset($container->services[')) {
            throw new LogicException('Missing circular service.');
        }

        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['loop pairs '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable circular services for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
