<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Dumper;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_inline_graph as inlineGraph;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_inline_graph')) {
    throw new \LogicException('Unexpected graph backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$builder->setAlias('product', 'item');
$dumper = new PhpDumper($builder);
$walk = (new \ReflectionMethod($dumper, 'getDefinitionsFromArguments'))->getClosure($dumper);
$child = new Definition('Item', [new Reference('product', 4)]);
$root = (new Definition('Page', [$child, $child]))->setProperty('late', new Reference('item', 1));
if ('ordinary' === $phase && $native) {
    if (true !== inlineGraph($builder, new Definition('Empty'), false)
        || null !== inlineGraph($builder, $root, false)
        || [[[$root, 1], [$child, 2]], ['item' => [2, 1, true]]] !== inlineGraph($builder, $root, true)
    ) {
        throw new \LogicException('Unexpected native counts.');
    }
    $custom = new class extends Definition {
        public function getArguments(): array
        {
            throw new \LogicException('Native graph called PHP.');
        }
    };
    $lazy = (new \ReflectionClass(Definition::class))->newLazyGhost(static function () {
        throw new \LogicException('Initialized lazy definition.');
    });
    $linked = new Reference('item');
    foreach ([$custom, $lazy, new Definition('Custom', [$child, $custom]), new Definition('Linked', [&$linked]), 'Page', null, $linked] as $unsupported) {
        if (null !== inlineGraph($builder, $unsupported, true)) {
            throw new \LogicException('Expected fallback.');
        }
    }
    $builder->setAlias('a', 'b');
    $builder->setAlias('b', 'a');
    if (null !== inlineGraph($builder, new Definition('Cycle', [new Reference('a')]), true)) {
        throw new \LogicException('Circular aliases require PHP.');
    }
}

$calls = [];
if ('late' === $phase) {
    $walk([$root], null, $calls);
} elseif ('unique' === $phase) {
    $walk([$child], null, $calls);
}
if ('ordinary' !== $phase) {
    function min($a, $b)
    {
        ++$GLOBALS['merges'];

        return max($a, $b);
    }
}

$GLOBALS['merges'] = 0;
$custom = \in_array($phase, ['early', 'unique'], true);
for ($i = 0; $i < 4; ++$i) {
    $calls = [];
    $items = $walk([$root], null, $calls);
    if (2 !== $items[$child] || ['item' => [2, $custom ? 4 : 1, true]] !== $calls) {
        throw new \LogicException('Unexpected reference merge.');
    }
}
if (($custom ? 4 : 0) !== $GLOBALS['merges']) {
    throw new \LogicException('Changed namespace binding.');
}
