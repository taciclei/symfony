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

use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_merge as builtinMerge;
use function array_unique as builtinUnique;
use function symfony_rust_behavior_tags as behaviorTags;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \function_exists('symfony_rust_behavior_tags')) {
    throw new \LogicException('Unexpected behavior tag backend.');
}

if ($native) {
    foreach ([2, 8, 9, 1024] as $size) {
        $left = array_fill(0, $size, '0');
        $right = [9 => '0', 18 => '01', 1 => "\0\xff", 2 => '01'];
        $names = behaviorTags($left, $right);
        $names[] = 'next';
        if (['0', $size + 1 => '01', "\0\xff", 'next'] !== $names) {
            throw new \LogicException('Unexpected offsets for merged tags.');
        }
    }
    $one = ['tag'];
    $copy = behaviorTags([], $one);
    $copy[0] = 'changed';
    $deleted = $one;
    $deleted[100] = 'unused';
    unset($deleted[100]);
    next($deleted);
    $fresh = behaviorTags($deleted, []);
    $fresh[] = 'after';
    if (['tag'] !== $one || ['tag', 'after'] !== $fresh || 0 !== key($fresh)) {
        throw new \LogicException('Single tags must preserve copy on write and reset offsets.');
    }
    $tag = 'a';
    if (null !== behaviorTags(['key' => 'a'], []) || null !== behaviorTags([&$tag], []) || null !== behaviorTags([true], [])) {
        throw new \LogicException('A direct call must leave PHP function resolution untouched.');
    }
}

$key = 'container.behavior_describing_tags';
$builder = new ContainerBuilder();
$pass = new AddBehaviorDescribingTagsPass(['one', 'one', 'two']);
$when = $argv[2] ?? null;
if ('early' !== $when) {
    if ('error' === $when) {
        $builder->setParameter($key, 0);
        try {
            $pass->process($builder);
            throw new \LogicException('A non-array must raise a TypeError.');
        } catch (\TypeError $e) {
            if (!str_starts_with($e->getMessage(), 'array_merge(')) {
                throw $e;
            }
        }
    } else {
        if ('empty' === $when) {
            $builder->setParameter($key, []);
        }
        $pass->process($builder);
    }
    if ($native && false !== behaviorTags([], [true])) {
        throw new \LogicException('A bound pass must retain its built-in fallback.');
    }
}

if (null !== $when) {
    function array_merge(...$arrays): array
    {
        $GLOBALS['calls'][] = 'merge';

        return [...builtinMerge(...$arrays), 'extra'];
    }

    function array_unique(array $values): array
    {
        $GLOBALS['calls'][] = 'unique';

        return ['wrap', ...builtinUnique($values)];
    }
}

$early = 'early' === $when;
foreach ([['base'], ['custom' => false, 'n' => 1, 'same' => true]] as $tags) {
    $calls = [];
    $builder->setParameter($key, $tags);
    $pass->process($builder);
    $input = builtinMerge($tags, ['one', 'one', 'two']);
    $expected = $early ? ['wrap', ...builtinUnique([...$input, 'extra'])] : builtinUnique($input);
    if ($expected !== $builder->getParameter($key) || $calls !== ($early ? ['merge', 'unique'] : [])) {
        throw new \LogicException('Namespace functions must bind on the first pass.');
    }
}
