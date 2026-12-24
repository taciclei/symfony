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

use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function symfony_rust_tagged_class_map as taggedClassMap;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_tagged_class_map')) {
    throw new \LogicException('Unexpected class map backend.');
}

$builder = new ContainerBuilder();
$builder->register('first', 'First')->addResourceTag('item', ['key' => '7']);
$builder->register('second', 'Second')->addResourceTag('item', ['key' => 7, 'priority' => 4]);
$builder->register('reader')->addArgument($map = new TaggedClassMapArgument('item', 'key'));
$pass = new ResolveTaggedClassMapArgumentPass();
$rows = [[0, 0, '7', 'first', 'First', [], null], [4, 0, 7, 'second', 'Second', [], 4]];
$expected = [7 => 'Second'];

switch ($argv[2]) {
    case 'priority':
        if ($native && ($expected !== taggedClassMap($rows) || [] !== taggedClassMap([]))) {
            throw new \LogicException('Invalid priority order.');
        }
        break;

    case 'fallback':
        if ($native) {
            $invalid = $rows;
            $invalid[1][2] = [];
            $reference = $rows;
            $reference[0][2] = &$key;
            $key = 'index';
            if (null !== taggedClassMap($invalid) || null !== taggedClassMap($reference) || null !== taggedClassMap([1 => $rows[1]])) {
                throw new \LogicException('Expected PHP to handle unsupported rows.');
            }
        }
        $builder->getDefinition('first')->addResourceTag('item', ['key' => '007', 'priority' => '2e0']);
        $expected['007'] = 'First';
        break;

    case 'override':
        function uasort(array &$array, callable $compare): bool
        {
            $GLOBALS['observed'][] = \count($array);

            return true;
        }
        if ($native && null !== taggedClassMap($rows)) {
            throw new \LogicException('Namespaced sort was bypassed.');
        }
        $expected = [7 => 'First'];
        break;

    default:
        throw new \LogicException('Unknown class map check.');
}

for ($i = 0; $i < 2; ++$i) {
    $pass->process($builder);
    if ($expected !== $map->getValues()) {
        throw new \LogicException('Invalid class map.');
    }
}
if ('override' === $argv[2] && [2, 2] !== $GLOBALS['observed']) {
    throw new \LogicException('Expected two complete lists.');
}
