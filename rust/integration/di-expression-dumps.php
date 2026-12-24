<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_expression_dump')) {
    throw new LogicException('Unexpected expression backend.');
}

$builder = new ContainerBuilder();
$builder->register('product', stdClass::class)->setPublic(true);
$builder->setAlias('label', 'product')->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
$emit = Closure::bind(static fn ($definition, $prefix = '') => $dumper->addNewInstance($definition, $prefix), null, PhpDumper::class);
$state = Closure::bind(static fn () => [$dumper->addGetService, $dumper->locatedIds, $dumper->exportedVariables], null, PhpDumper::class);
$locator = Closure::bind(static fn ($args) => $dumper->dumpValue(new ServiceLocatorArgument($args)), null, PhpDumper::class);
$factory = (new Definition('int'))->setFactory('@=args.count()');
$emit($factory);
$emit($factory->setArguments([23]));
$bound = static fn () => (new ReflectionMethod($dumper, 'addNewInstance'))->getStaticVariables();
if ('roots' === $phase) {
    $typed = new TypedReference('label', 'Shop\Item');
    for ($i = 0; $i < 4096; ++$i) {
        $args = match ($i % 4) {
            0 => [],
            1 => [$i, null, false],
            2 => ['item' => $typed, -$i => true],
            3 => [3 => 'sku', 9 => $i],
        };
        $factory->setArguments($args);
        $code = $emit($factory, 'return (');
        $expected = $locator($args);
        if ('return ((($args = '.$expected.') ? ($args->count()) : null));'."\n" !== $code || !$state()[0]) {
            throw new LogicException('Unexpected expression source.');
        }
        if ($native && $i > 8 && ($expected !== symfony_rust_expression_dump($dumper, $factory, $bound()['expressionBound'])
            || 1 === $i % 4 && false !== symfony_rust_instance_statement($dumper, $factory, '', $bound()['statementBound'], true))) {
            throw new LogicException('An eligible factory missed the native locator or repeated argument export.');
        }
    }
} elseif ('live' === $phase) {
    $value = 19;
    foreach ([[&$value], [1.25], [['nested']], [new Reference('missing')], array_fill(0, 4097, 1)] as $args) {
        $factory->setArguments($args);
        $before = $state();
        if ($native && (null !== symfony_rust_expression_dump($dumper, $factory, \PHP_INT_MAX)
            || false === symfony_rust_instance_statement($dumper, $factory, '', \PHP_INT_MAX, true) || $before !== $state())) {
            throw new LogicException('Unsupported input must keep the original reads.');
        }
    }
    $custom = new class extends Definition {};
    if ($native && (null !== symfony_rust_expression_dump($dumper, $custom, 0)
        || null !== symfony_rust_expression_dump($dumper, [], 0)
        || null !== symfony_rust_expression_dump(null, $factory, 0)
        || null !== symfony_rust_expression_dump($dumper, $factory, false))) {
        throw new LogicException('Unexpected expression adapter input.');
    }
    $factory->setArguments(['typed' => new TypedReference('label', 'Cart')]);
    $before = $state();
    if ($native) {
        $pending = symfony_rust_expression_dump($dumper, $factory, \PHP_INT_MAX);
        if (!is_array($pending) || !isset($pending[1]['product'], $pending[2]['Cart']) || $before !== $state()) {
            throw new LogicException('Locator exports leaked before publication.');
        }
    }
    $emit($factory);
    if (!isset($state()[1]['product'], $state()[2]['Cart'])) {
        throw new LogicException('The typed argument was not published.');
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 256; ++$i) {
        $ref = new TypedReference('label', 'Product');
        $weak = WeakReference::create($ref);
        $factory->setArguments([$ref]);
        $emit($factory);
        $factory->setArguments([]);
        unset($ref);
        if (null !== $weak->get() || !str_contains($emit($factory), '(...), [], [])')) {
            throw new LogicException('A discarded reference survived its argument list.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown expression dump phase.');
}

echo 'Expression dump checks passed ('.$phase.").\n";
