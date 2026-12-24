<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\InlineVariables;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

use function symfony_rust_inline_variables as inlineVariables;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_inline_variables')) {
    throw new \LogicException('Unexpected variable backend.');
}

$builder = new ContainerBuilder();
foreach (['main', 'item', 'fresh', 'catalog'] as $id) {
    $builder->register($id, \stdClass::class)->setPublic(true)->setShared('fresh' !== $id);
}
$builder->compile();
$builder->setAlias('store', 'catalog');
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$root = $builder->getDefinition('main');
$emit = (new \ReflectionMethod($dumper, 'addInlineVariables'))->getClosure($dumper);
$map = new \ReflectionProperty($dumper, 'referenceVariables');
$counter = new \ReflectionProperty($dumper, 'variableCount');
$calls = ['main' => [2, 1, false], 'catalog' => [2, 1, true], 'fresh' => [3, 1, true], 'item' => [1, 1, true], 'service_container' => [3, 1, false]];
(new \ReflectionProperty($dumper, 'serviceCalls'))->setValue($dumper, $calls);
$item = new TypedReference('item', 'Item');
$fresh = new Reference('fresh');
$catalog = new Reference('store');
if ($native) {
    if (true !== inlineVariables($dumper, 'main', [[$item, $fresh], null, ['target' => new Reference('service_container')]])
        || true !== inlineVariables($dumper, 'main', 'fresh')
        || ['catalog', 1] !== inlineVariables($dumper, 'main', 'store')
        || [$catalog, $fresh, $item] !== inlineVariables($dumper, 'main', [$item, [$catalog], [[$fresh, $item]]])
        || null !== inlineVariables($dumper, 'main', 'main')
        || null !== inlineVariables($dumper, 'main', 'unknown')
        || null !== inlineVariables($dumper, 'main', [&$item])
        || null !== inlineVariables($dumper, 'main', [new class('item') extends Reference {}])
        || null !== inlineVariables(null, 'main', [])
    ) {
        throw new \LogicException('Unexpected native variable selection.');
    }

    $circular = new \ReflectionProperty($dumper, 'circularReferences');
    $circular->setValue($dumper, ['main' => ['catalog' => false]]);
    if (null !== inlineVariables($dumper, 'main', 'store')) {
        throw new \LogicException('Circular targets require PHP.');
    }
    $circular->setValue($dumper, []);
}

// Exercise the same loop with arrays returned by Rust and nested PHP values.
$custom = new class('store') extends Reference {
    public int $casts = 0;

    public function __toString(): string
    {
        ++$this->casts;

        return parent::__toString();
    }
};
for ($i = 0; $i < 512; ++$i) {
    $map->setValue($dumper, []);
    $counter->setValue($dumper, 0);
    $args = [$item, [false, ['entry' => [$i % 4 ? $catalog : $custom]], null], [$fresh, $catalog]];
    $code = $emit('main', $root, $args, (bool) ($i % 2));
    if ("        \$a = (\$container->services['catalog'] ??= new \\stdClass());\n" !== $code
        || '' !== $emit('main', $root, [$catalog], false)
        || 1 !== $counter->getValue($dumper)
    ) {
        throw new \LogicException('Unexpected assignment or reservation.');
    }
}
if (128 !== $custom->casts) {
    throw new \LogicException('Unexpected reference conversion count.');
}
