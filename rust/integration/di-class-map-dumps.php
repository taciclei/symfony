<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_array_dump')) {
    throw new LogicException('Unexpected array dump support.');
}

$render = Closure::bind(static fn ($d, $arg, $interpolate = true) => $d->dumpValue($arg, $interpolate), null, PhpDumper::class);
$state = Closure::bind(static fn ($d) => $d->exportedVariables, null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->register('handler', stdClass::class)->setPublic(true);
$builder->setAlias('alias', 'handler')->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$map = new TaggedClassMapArgument('app.handlers', 'key');
$map->setValues(['one' => 'App\Item', 'two' => 'App\Item', -1 => 'App\Last']);
$input = $map->getValues();
$expected = $render(clone $dumper, $map);
$before = $state($dumper);
if ($native && (!is_int(symfony_rust_array_dump($dumper, $input, true, 0))
    || $before !== $state($dumper)
    || $expected !== symfony_rust_array_dump($dumper, $input, true, \PHP_INT_MAX))
) {
    throw new LogicException('A fresh map must bind without writes and then render natively.');
}
if ($expected !== $render($dumper, $map) || ['one', 'App\Item', 'two', 'App\Last'] !== array_keys($state($dumper))) {
    throw new LogicException('Class map export order changed.');
}

if ('roots' === $phase) {
    $values = ['gaps' => [0 => '%%a%%', 2 => -1, 3 => 0.5, 5 => true, 6 => null], 'empty' => []];
    foreach ([true, false] as $interpolate) {
        $expected = $render(clone $dumper, $values, $interpolate);
        $snapshot = $state($dumper);
        if ($native && $expected !== symfony_rust_array_dump($dumper, $values, $interpolate, \PHP_INT_MAX)) {
            throw new LogicException('A nested array failed native selection.');
        }
        for ($i = 0; $i < 2048; ++$i) {
            if ($expected !== $render($dumper, $values, $interpolate)) {
                throw new LogicException('A cached export lost the interpolation mode.');
            }
        }
        if ($interpolate && isset($snapshot['gaps'])) {
            throw new LogicException('The snapshot changed during export.');
        }
    }
    if ($native && '[]' !== symfony_rust_array_dump($dumper, [], true, \PHP_INT_MAX)) {
        throw new LogicException('Empty arrays must render without a scratch buffer.');
    }
} elseif ('live' === $phase) {
    $custom = new class('handler') extends Reference {
        public function __toString(): string
        {
            return 'service_container';
        }
    };
    $before = $state($dumper);
    foreach ([$custom, '%handler%', "line\nbreak", new stdClass()] as $value) {
        $values = ['first' => 'New', 'later' => $value];
        if ($native && (null !== symfony_rust_array_dump($dumper, $values, true, \PHP_INT_MAX) || $before !== $state($dumper))) {
            throw new LogicException('A declined array leaked an earlier export.');
        }
    }
    if ('[$container]' !== $render($dumper, [$custom])) {
        throw new LogicException('The reference callback did not run.');
    }
    $ref = new TypedReference('alias', stdClass::class);
    foreach ([true, false, true] as $shared) {
        $builder->getDefinition('handler')->setShared($shared);
        $expected = $render(clone $dumper, [$ref]);
        if ($shared !== str_contains($expected, '??=') || $native && $expected !== symfony_rust_array_dump($dumper, [$ref], true, \PHP_INT_MAX)) {
            throw new LogicException('Service sharing did not follow the current definition.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $ref = new Reference('missing.'.$i, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $weak = WeakReference::create($ref);
        $values = ['item'.$i => $ref];
        $source = $native ? symfony_rust_array_dump($dumper, $values, true, \PHP_INT_MAX) : $render($dumper, $values);
        unset($values, $ref);
        if ($weak->get() || "['item".$i."' => null]" !== $source) {
            throw new LogicException('Unexpected array source or retained reference.');
        }
    }
} else {
    throw new LogicException('Unknown class map phase.');
}

echo 'Class map dump checks passed ('.$phase.").\n";
