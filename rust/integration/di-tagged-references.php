<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

use function symfony_rust_tagged_references as taggedReferences;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== function_exists('symfony_rust_tagged_references')) {
    throw new LogicException('Unexpected tagged references backend.');
}

$builder = new ContainerBuilder();
$plain = [1, 0, null, 'plain', null, [], 1];
$typed = [2, 0, 'key', stdClass::class, stdClass::class, [], 2];
$loads = [];
$loader = static function (string $class) use (&$loads) {
    $loads[] = $class;
};
spl_autoload_register($loader, true, true);
try {
    if ($native && ([] !== taggedReferences([]) || null !== taggedReferences(null))) {
        throw new LogicException('Unexpected empty result.');
    }
    foreach ([Reference::class => $plain, TypedReference::class => $typed] as $class => $row) {
        if ($native && !class_exists($class, false) && null !== taggedReferences([$row])) {
            throw new LogicException('Expected PHP to load the reference class.');
        }
    }
    if ($loads) {
        throw new LogicException('A native probe triggered an autoload.');
    }
} finally {
    spl_autoload_unregister($loader);
}

$iterator = new TaggedIteratorArgument('work', 'key');
$builder->register('consumer')->addArgument($iterator)->addTag('work');
$builder->register('other')->addTag('work', ['key' => '01', 'priority' => 1]);
$builder->register(stdClass::class, stdClass::class)->addTag('work', ['key' => -3, 'priority' => 2]);
$pass = new ResolveTaggedIteratorArgumentPass();
$pass->process($builder);
$expected = serialize([-3 => new TypedReference(stdClass::class, stdClass::class, 1, '-3'), '01' => new Reference('other')]);
if (serialize($iterator->getValues()) !== $expected) {
    throw new LogicException('First-use autoload changed the references.');
}
for ($i = 0; $i < 256; ++$i) {
    $pass->process($builder);
    if (serialize($iterator->getValues()) !== $expected) {
        throw new LogicException('Tagged iterator result changed.');
    }
}

if (!$native) {
    return;
}

if (serialize([new Reference('plain')]) !== serialize(taggedReferences([$plain]))) {
    throw new LogicException('The native path must handle a plain reference.');
}
$map = [[1, 0, 1, 'end', null, [], 1], $typed, [3, 0, '1', 'early', stdClass::class, [], 3]];
$expected = [1 => new Reference('end'), 'key' => new TypedReference(stdClass::class, stdClass::class, 1, 'key')];
if (serialize($expected) !== serialize(taggedReferences($map))) {
    throw new LogicException('A duplicate PHP key must keep its position and last value.');
}
foreach ([2 => false, 3 => [], 4 => new stdClass(), 5 => ['before' => 'x']] as $slot => $value) {
    $row = $typed;
    $row[$slot] = $value;
    if (null !== taggedReferences([$typed, $row])) {
        throw new LogicException('Invalid late field accepted.');
    }
    $valid = $typed[$slot];
    $row[$slot] = &$valid;
    if (null !== taggedReferences([$typed, $row])) {
        throw new LogicException('Aliased field accepted.');
    }
    unset($row, $valid);
}
$limit = $typed;
$limit[2] = \PHP_INT_MAX;
foreach ([[$limit, $plain], [1 => $typed], [$plain, []], [&$typed], [[$plain]]] as $bad) {
    if (null !== taggedReferences($bad)) {
        throw new LogicException('Invalid input must return to PHP before allocating objects.');
    }
}
