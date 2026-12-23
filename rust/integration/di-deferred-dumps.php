<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_iterator_dump')) {
    throw new LogicException('Unexpected iterator dump support.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$state = Closure::bind(static fn ($dumper) => $dumper->exportedVariables, null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->register('leaf', stdClass::class)->setPublic(true);
$builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$typed = new TypedReference('leaf', 'App\Item');
$optional = new Reference('fresh', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
$warm = new IteratorArgument(['key' => $typed, $optional, 7 => 'literal']);
$first = $render($dumper, $warm);
if ($native && ($first !== symfony_rust_iterator_dump($dumper, $warm->getValues(), \PHP_INT_MAX)
    || !is_int(symfony_rust_iterator_dump($dumper, $warm->getValues(), 0)))
) {
    throw new LogicException('Expected a binding request followed by native iterator code.');
}

if ('roots' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $values = ['item' => $typed, 9 => false, 'skip' => $optional, $i - 4100 => $i, 'value' => 'literal'];
        unset($values[9]);
        $code = $render($dumper, new IteratorArgument($values));
        if (!str_contains($code, "yield 'item' => (\$container->services['leaf'] ??= new \\stdClass());")
            || !str_contains($code, "yield 'skip' => null;")
            || !str_contains($code, 'yield '.($i - 4100).' => '.$i.';')
            || !str_ends_with($code, "fn () => 3 + (int) (isset(\$container->services['fresh'])))")
            || $native && $code !== symfony_rust_iterator_dump($dumper, $values, \PHP_INT_MAX)
        ) {
            throw new LogicException('Iterator keys, guard or count changed.');
        }
    }
} elseif ('live' === $phase) {
    $custom = new class('leaf') extends Reference {
        public int $calls = 0;

        public function __toString(): string
        {
            return ++$this->calls % 2 ? 'leaf' : 'fresh';
        }
    };
    for ($i = 1; $i <= 4096; ++$i) {
        $values = ['new'.$i => 1, 'custom' => $custom];
        $before = $state($dumper);
        if ($native && (null !== symfony_rust_iterator_dump($dumper, $values, \PHP_INT_MAX) || $before !== $state($dumper))) {
            throw new LogicException('An unsupported row committed partial exports.');
        }
        $code = $render($dumper, new IteratorArgument($values));
        unset($before);
        if ($custom->calls !== $i || (bool) ($i % 2) !== str_contains($code, "services['leaf']") || $first !== $render($dumper, $warm)) {
            throw new LogicException('Custom reference evaluated out of order.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $key = 'entry'.$i;
        $ref = new TypedReference('leaf', 'Item'.$i);
        $weak = WeakReference::create($ref);
        $arg = new IteratorArgument([$key => $ref]);
        $batch = $native ? symfony_rust_iterator_dump($dumper, $arg->getValues(), \PHP_INT_MAX) : null;
        $code = $render($dumper, $arg);
        unset($arg, $ref);
        if ($weak->get() || !str_contains($code, "yield '$key' => ")
            || $native && [$code, [$key => "'$key'"]] !== $batch
        ) {
            throw new LogicException('Unexpected export delta or retained reference.');
        }
    }
} else {
    throw new LogicException('Unknown iterator dump phase.');
}

echo 'Iterator dump checks passed ('.$phase.").\n";
