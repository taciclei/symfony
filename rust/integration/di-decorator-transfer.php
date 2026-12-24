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
use function symfony_rust_decorator_transfer as transferDecoratorTags;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \function_exists('symfony_rust_decorator_transfer')) {
    throw new \LogicException('Unexpected decorator transfer backend.');
}

if ($native) {
    $tags = ['gone' => [], 'proxy' => [], -4 => false, '01' => [], "t\0\xff" => 'bin', 'role' => [], 'null' => null];
    unset($tags['gone']);
    $result = transferDecoratorTags($tags, [9 => '-4', 13 => 'null', 5 => -4, "t\0\xff", 'proxy']);
    if ([['01' => [], 'role' => [], 'null' => null], [-4 => false, "t\0\xff" => 'bin', 'proxy' => []]] !== $result
        || [] !== transferDecoratorTags($tags, ['absent', 'null']) || !isset($tags['proxy'])) {
        throw new \LogicException('Tag order, numeric key conversion or source isolation changed.');
    }

    $value = ['shared'];
    if (null !== transferDecoratorTags(['proxy' => [], 'role' => &$value], ['proxy', 'role'])
        || null !== transferDecoratorTags(['proxy' => []], ['proxy', []])
        || null !== transferDecoratorTags($tags, ['proxy', true])
        || null !== transferDecoratorTags($tags, new \ArrayIterator(['proxy']))) {
        throw new \LogicException('An unsafe transfer must leave all work to PHP.');
    }

    $object = new \stdClass();
    $weak = \WeakReference::create($object);
    $tags = ['proxy' => [$object], 'logger' => []];
    [$roles, $kept] = transferDecoratorTags($tags, ['proxy', 'logger', 'proxy']);
    $kept['logger'][] = 1;
    if ($roles || $tags['logger'] || $kept['proxy'][0] !== $object) {
        throw new \LogicException('A shared tag map must separate on write.');
    }
    unset($object, $tags, $kept);
    if (null !== $weak->get()) {
        throw new \LogicException('A tag object survived the last owner.');
    }

    $tags = ['proxy' => [], 'logger' => [], 42 => 'removed'];
    unset($tags[42]);
    end($tags);
    [, $kept] = transferDecoratorTags($tags, ['proxy', 'logger']);
    $kept[] = 'next';
    if ('proxy' !== key($kept) || 0 !== array_key_last($kept)) {
        throw new \LogicException('Rebuilt inner tags need a fresh cursor and append index.');
    }
}

function decorateStorage(DecoratorServicePass $pass): array
{
    $builder = new ContainerBuilder();
    $inner = $builder->register('storage')->addTag('proxy')->addTag('role');
    $outer = $builder->register('outer')->setDecoratedService('storage')->addTag('custom');
    $pass->process($builder);
    if (['proxy' => [[]]] !== $inner->getTags()) {
        throw new \LogicException('The proxy tag must remain on storage.');
    }

    return $outer->getTags();
}

$pass = new DecoratorServicePass();
$when = $argv[2] ?? null;
if ('late' === $when) {
    decorateStorage($pass);
} elseif ('empty' === $when) {
    $pass->process(new ContainerBuilder());
}

if (null !== $when) {
    function array_merge(...$arrays): array
    {
        if (isset($arrays[0]['role'])) {
            $GLOBALS['calls'][] = $arrays;
            $arrays[] = ['override' => []];
        }

        return builtinMerge(...$arrays);
    }
}

$override = 'early' === $when || 'empty' === $when;
for ($i = 0; $i < 8; ++$i) {
    $calls = [];
    $outer = decorateStorage($pass);
    if ($override !== isset($outer['override']) || $calls !== ($override ? [[['role' => [[]]], ['custom' => [[]]]]] : [])) {
        throw new \LogicException('The tag merge must retain its own namespace binding.');
    }
}
