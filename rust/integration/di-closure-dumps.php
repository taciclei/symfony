<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_closure_dump')) {
    throw new LogicException('Unexpected service closure dump support.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$state = Closure::bind(static fn ($dumper) => $dumper->exportedVariables, null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->register('leaf', stdClass::class)->setPublic(true);
$builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$typed = new TypedReference('leaf', '?App\Item');
$warm = new ServiceClosureArgument($typed);
$first = $render($dumper, $warm);
if ($native && ($first !== symfony_rust_closure_dump($dumper, $typed, \PHP_INT_MAX)
    || !is_int(symfony_rust_closure_dump($dumper, $typed, 0)))
) {
    throw new LogicException('Expected a binding request followed by native closure code.');
}

if ('roots' === $phase) {
    $name = 'App\Catalog\Domain\Handler\PersistCatalogChanges';
    $builder->getDefinition('fresh')->setClass($name);
    $fresh = new TypedReference('fresh', $name, ContainerInterface::NULL_ON_INVALID_REFERENCE);
    $cold = $native ? symfony_rust_closure_dump($dumper, $fresh, \PHP_INT_MAX) : null;
    $expected = $render($dumper, new ServiceClosureArgument($fresh));
    if ($native && [$expected, [$name => var_export($name, true), 'fresh' => "'fresh'"]] !== $cold) {
        throw new LogicException('Long class exports must precede the declared ID.');
    }
    for ($i = 0; $i < 4096; ++$i) {
        $type = $i % 2 ? '?App\Item' : 'App\Item|Other';
        $value = new TypedReference('leaf', $type);
        $code = $render($dumper, new ServiceClosureArgument($value));
        if (!str_contains($code, $i % 2 ? 'fn (): ?\App\Item' : 'fn (): \App\Item|\Other')
            || $native && $code !== symfony_rust_closure_dump($dumper, $value, \PHP_INT_MAX)
            || $expected !== $render($dumper, new ServiceClosureArgument($fresh))
        ) {
            throw new LogicException('Unexpected service closure declaration.');
        }
    }
} elseif ('live' === $phase) {
    $custom = new class('leaf', 'Item') extends TypedReference {
        public int $calls = 0;

        public function getType(): string
        {
            return 'Item'.++$this->calls;
        }
    };
    $arg = new ServiceClosureArgument($custom);
    $marker = new Reference(str_repeat('x', 38).'ENV_name');
    for ($i = 1; $i <= 4096; ++$i) {
        $before = $state($dumper);
        if ($native && (null !== symfony_rust_closure_dump($dumper, $custom, \PHP_INT_MAX)
            || null !== symfony_rust_closure_dump($dumper, $marker, \PHP_INT_MAX)
            || $before !== $state($dumper))
        ) {
            throw new LogicException('A fallback exposed a partially rendered closure.');
        }
        $code = $render($dumper, $arg);
        if ($custom->calls !== $i || !str_contains($code, 'fn (): \\Item'.$i.' => ') || $first !== $render($dumper, $warm)) {
            throw new LogicException('Overridden type getter evaluated out of order.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $key = 'missing'.$i;
        $ref = new TypedReference($key, 'Item'.$i, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $weak = WeakReference::create($ref);
        $arg = new ServiceClosureArgument($ref);
        $batch = $native ? symfony_rust_closure_dump($dumper, $ref, \PHP_INT_MAX) : null;
        $code = $render($dumper, $arg);
        unset($arg, $ref);
        if ($weak->get() || !str_ends_with($code, 'fn (): ?\\Item'.$i.' => null')
            || $native && [$code, [$key => "'$key'"]] !== $batch
        ) {
            throw new LogicException('Unexpected closure exports or retained reference.');
        }
    }
} else {
    throw new LogicException('Unknown service closure phase.');
}

echo 'Service closure dump checks passed ('.$phase.").\n";
