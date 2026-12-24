<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_pop as originalPop;
use function array_search as originalSearch;
use function symfony_rust_decorator_bindings as stackBindings;
use function symfony_rust_decorator_stack as expandStack;
use function symfony_rust_decorator_stacks as collectStacks;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
foreach (['bindings', 'stack', 'stacks'] as $operation) {
    if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_decorator_'.$operation)) {
        throw new \LogicException('Unexpected decorator stack backend.');
    }
}

$pass = new ResolveDecoratorStackPass();
$exercise = static function () use ($pass) {
    $builder = new ContainerBuilder();
    $builder->setDefinition('outer', (new ChildDefinition(''))->addTag('container.stack')->setArguments([new Reference('inner'), new Alias('leaf')]));
    $builder->setDefinition('inner', (new ChildDefinition(''))->addTag('container.stack')->setArguments(['named' => new Definition()]));
    $pass->process($builder);

    if ('.outer.0.inner.named' !== (string) $builder->getAlias('outer')
        || '.inner.named' !== $builder->getDefinition('.outer.0.inner.named')->getParent()
        || 'leaf' !== $builder->getDefinition('.outer.1leaf')->getParent()
    ) {
        throw new \LogicException('Unexpected nested parent.');
    }
};

$phase = $argv[2] ?? 'roots';
if ('late' === $phase) {
    $exercise();
}
if ('roots' !== $phase) {
    function array_search(mixed $needle, array $haystack, bool $strict = false): int|string|false
    {
        $GLOBALS['stackCalls'][] = ['search', $needle];

        return originalSearch($needle, $haystack, $strict);
    }

    function array_pop(array &$array): mixed
    {
        $GLOBALS['stackCalls'][] = ['pop', $array];

        return originalPop($array);
    }
}
$expected = 'override' === $phase ? [
    ['search', 'outer'],
    ['search', 'inner'],
    ['pop', ['outer', 'inner']],
    ['pop', ['outer', 'leaf']],
    ['search', 'inner'],
] : [];
for ($i = 0; $i < 8; ++$i) {
    $GLOBALS['stackCalls'] = [];
    $exercise();
    if ($expected !== $GLOBALS['stackCalls']) {
        throw new \LogicException('Unexpected namespace binding in '.$phase);
    }
}

if ($native && 'roots' === $phase) {
    $inline = new Definition();
    $stack = (new ChildDefinition(''))->addTag('container.stack')->setArguments([$inline]);
    $tagged = (clone $stack)->addTag('container.tag_decorator', ['decorates_tag' => 'demo']);
    $definitions = [1 => $stack, '01' => $stack, 'plain' => $inline];
    if (!stackBindings(false) || !stackBindings(true)
        || [1 => [$inline], '01' => [$inline]] !== collectStacks($definitions)
        || [] !== collectStacks([$inline])
        || null !== collectStacks([$stack, $tagged])
        || null !== collectStacks([$stack, new class extends Definition {}])
        || null !== collectStacks([(new ChildDefinition(''))->addTag('container.stack')])
        || null !== collectStacks([(new Definition())->addTag('container.stack')])
        || null !== expandStack(['a' => [new Reference('leaf')]], 'a', false)
        || null !== expandStack(['a' => [new ChildDefinition('a')]], 'a', true)
        || null !== expandStack(['a' => [new class('b') extends Reference {}]], 'a', true)
        || null !== expandStack(['a' => [null]], 'a', true)
        || null !== expandStack(['a' => ['ab' => $inline, 'a' => new Alias('b')]], 'a', true)
        || null !== expandStack([], [], true)
    ) {
        throw new \LogicException('Unsafe stack input accepted or ordinary stack rejected.');
    }
    $stacks = ['x' => [new Alias('1')], 1 => [new Reference('01')], '01' => [new Reference('1')]];
    if (['1', '01', '1'] !== expandStack($stacks, 'x', true)) {
        throw new \LogicException('Unexpected cycle path.');
    }
    $long = [];
    for ($i = 0; $i < 80; ++$i) {
        $long['level'.$i] = [new Reference('level'.($i + 1))];
    }
    if (null !== expandStack($long, 'level0', true)) {
        throw new \LogicException('Deep recursion should return to PHP.');
    }
    for ($i = 0; $i < 4096; ++$i) {
        $child = new Definition();
        $weak = \WeakReference::create($child);
        $id = "raw\0\xff".$i;
        $stack->setArguments([$id => $child, -1 => new Reference('leaf')]);
        $tables = collectStacks(['root' => $stack]);
        if (['.root.'.$id => $child, '.root.-1leaf' => 'leaf'] !== expandStack($tables, 'root', true)) {
            throw new \LogicException('Changed key bytes, identity or signed index.');
        }
        $stack->setArguments([]);
        unset($tables, $child);
        if (null !== $weak->get()) {
            throw new \LogicException('Retained a previous decorator.');
        }
    }
}

echo "Decorator stack checks passed ($phase).\n";
