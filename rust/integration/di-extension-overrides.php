<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Definition;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_extension_overrides')) {
    throw new LogicException('Missing extension override selection.');
}

function compareOverrides(array $current, array $definitions, array $aliases, bool $native): void
{
    $expected = [];
    foreach ($current as $id => $definition) {
        if (isset($aliases[$id]) || (isset($definitions[$id]) && $definitions[$id] !== $definition)) {
            $expected[$id] = $definition;
        }
    }
    if ($current) {
        $last = array_key_last($current);
        $expected[$last] = $current[$last];
    }
    if ($native && $expected !== symfony_rust_extension_overrides($current, $definitions, $aliases)) {
        throw new LogicException('Unexpected override selection or iteration order.');
    }
}

$one = new Definition();
$two = clone $one;
$link = new Alias('one');
if ('roots' === $phase) {
    compareOverrides([], [], [], $native);
    if ($native) {
        $empty = symfony_rust_alias_order([]);
        if ([] !== $empty) {
            throw new LogicException('Unexpected empty alias order.');
        }
        $empty[] = $link;
        if ([$link] !== $empty || [] !== symfony_rust_alias_order([])) {
            throw new LogicException('Writing the result changed the empty array.');
        }
    }
    compareOverrides(['one' => $one, 'two' => $two], ['one' => $one, 'two' => $one], [], $native);
    compareOverrides([$one, $two, $one], [$one, $one], [$link], $native);
    $sparse = [0 => $one, 1 => $two, 2 => $one, 3 => $one];
    unset($sparse[1]);
    compareOverrides($sparse, [0 => $two, 2 => $two], [], $native);
    $current = ['new' => $one, -3 => $two, '007' => $one, 'gone' => $two, 7 => $two, 'last' => $one];
    unset($current['gone']);
    compareOverrides($current, ['007' => $two, 7 => $two, -3 => $one], [7 => $link], $native);
    compareOverrides(['b' => $one, 'a' => $two, 'x' => $one], ['a' => $one, 'b' => $two], [], $native);
} elseif ('live' === $phase) {
    $ref = $one;
    if ($native && (null !== symfony_rust_extension_overrides(null, [], [])
        || null !== symfony_rust_extension_overrides(['bad' => 1], [], [])
        || null !== symfony_rust_extension_overrides([&$ref], [], [])
        || null !== symfony_rust_extension_overrides([$one], [&$ref], [])
        || null !== symfony_rust_extension_overrides([$one], [], [&$link]))
    ) {
        throw new LogicException('Mutable entries must use the original iteration.');
    }

    $lazy = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
        throw new LogicException('Unexpected definition initialization.');
    });
    compareOverrides(['lazy' => $lazy, 'tail' => $one], ['lazy' => $two], [], $native);
    if ($native) {
        $snapshot = ['one' => $one, 'two' => $two];
        $all = symfony_rust_extension_overrides($snapshot, ['one' => $two], []);
        unset($all['one']);
        if (2 !== count($snapshot)) {
            throw new LogicException('The result mutated its input.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $replacement = new Definition();
        $watch = WeakReference::create($replacement);
        $definitions = $aliases = $current = [];
        for ($slot = 0; $slot < 6; ++$slot) {
            $id = 'slot.'.$slot;
            $current[$id] = $replacement;
            switch (($i >> (2 * $slot)) & 3) {
                case 0:
                    unset($current[$id]);
                    break;
                case 1:
                    $definitions[$id] = $replacement;
                    break;
                case 2:
                    $definitions[$id] = $one;
                    break;
                case 3:
                    $aliases[$id] = $link;
                    break;
            }
        }
        compareOverrides($current, $definitions, $aliases, $native);
        unset($replacement, $definitions, $current);
        if (null !== $watch->get()) {
            throw new LogicException('The scan kept a definition alive.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown extension override phase.');
}

echo "Extension override checks passed ($phase).\n";
