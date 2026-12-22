<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([ResolveClassPass::class, ContainerBuilder::class, Definition::class, ChildDefinition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new ResolveClassPass();
foreach (['empty', 'assigned', 'synthetic', 'error', 'dotted', 'falsey', 'resolve', 'classes', 'provided', 'errors', 'identifiers', 'children', 'custom', 'mixed', 'large'] as $case) {
    $size = match ($case) {
        'empty' => 0,
        'classes', 'provided', 'errors', 'identifiers', 'children', 'custom', 'mixed' => 32,
        'large' => 256,
        default => 1,
    };
    $builder = new ContainerBuilder();
    $expected = [];
    for ($i = 0; $i < $size; ++$i) {
        $type = match ($case) {
            'classes' => 'assigned',
            'provided' => 'synthetic',
            'errors' => 'error',
            'identifiers' => 'dotted',
            'mixed', 'large' => ['assigned', 'synthetic', 'dotted', 'assigned', 'error', 'assigned', 'falsey', 'child'][$i % 8],
            'children' => 0 === $i ? 'assigned' : 'child',
            default => $case,
        };
        $id = match ($type) {
            'resolve' => Definition::class,
            'dotted' => 'shop.item.'.$i,
            default => 'Shop\Item'.$i,
        };
        $expected[$id] = match ($type) {
            'assigned', 'custom', 'resolve', 'child' => Definition::class,
            'falsey' => '0',
            default => null,
        };
        $definition = match ($type) {
            'custom' => new class(Definition::class) extends Definition {},
            'child' => (new ChildDefinition('Shop\Item0'))->setClass(Definition::class),
            'synthetic' => (new Definition())->setSynthetic(true),
            'error' => (new Definition())->addError('later'),
            'resolve' => new Definition(),
            default => new Definition($expected[$id]),
        };
        $builder->setDefinition($id, $definition);
    }
    $count = max(10, intdiv($iterations, max(1, $size)));
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        if ('resolve' === $case) {
            for ($i = 0; $i < $count; ++$i) {
                $definition->setClass(null);
                $pass->process($builder);
            }
        } else {
            for ($i = 0; $i < $count; ++$i) {
                $pass->process($builder);
            }
        }
        $duration = hrtime(true) - $start;
        foreach ($expected as $id => $class) {
            if ($builder->getDefinition($id)->getClass() !== $class) {
                throw new LogicException('Unexpected class for '.$case.' '.$id.'.');
            }
        }
    }
    $results['class '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
