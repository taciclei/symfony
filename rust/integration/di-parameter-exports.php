<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

enum CatalogMode: string
{
    case Sale = 'sale';
}

enum SpecialMode implements ArgumentInterface
{
    case Invalid;

    public function getValues(): array
    {
        return [];
    }

    public function setValues(array $values): void
    {
    }
}

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_parameter_export')) {
    throw new LogicException('Unexpected parameter exporter.');
}

$render = Closure::bind(static fn ($d, $values, $indent, &$seen) => $d->exportParameters($values, '/items', $indent, $seen), null, PhpDumper::class);
$state = Closure::bind(static fn ($d) => $d->exportedVariables, null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$batch = ['a' => ['b' => 'sku', 4 => 'b'], 'mode' => CatalogMode::Sale];
$seen = false;
if ($native && (!is_int(symfony_rust_parameter_export($dumper, $batch, 12, 0)) || $state($dumper))) {
    throw new LogicException('An unbound batch published exports.');
}
$expected = $render(clone $dumper, $batch, 12, $seen);
if (!$seen || !str_contains($expected, '\CatalogMode::Sale')) {
    throw new LogicException('Missing enum expression.');
}
if ($native && [$expected] !== symfony_rust_parameter_export($dumper, $batch, 12, \PHP_INT_MAX)) {
    throw new LogicException('Unexpected enum batch.');
}
if ($expected !== $render($dumper, $batch, 12, $seen) || ['sku', 'b', 'a', 'mode'] !== array_keys($state($dumper))) {
    throw new LogicException('Unexpected export cache order.');
}

if ('roots' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $indent = [4, 8, 12, 16][$i % 4];
        $items = match ($i % 5) {
            0 => [],
            1 => [0, -42, \PHP_INT_MIN, null, false, true, -0.0],
            2 => ['one' => ['two' => CatalogMode::Sale]],
            3 => ['foo' => "App\\O'Neil", -1 => '%%label%%'],
            4 => [1 => 'sparse', 'missing' => false, 'nested' => []],
        };
        $seen = false;
        $source = $render($dumper, $items, $indent, $seen);
        if ($seen !== (2 === $i % 5) || $native && ($seen ? [$source] : $source) !== symfony_rust_parameter_export($dumper, $items, $indent, \PHP_INT_MAX)) {
            throw new LogicException('Parameter source or flag changed.');
        }
    }
} elseif ('live' === $phase) {
    foreach ([new Reference('late'), SpecialMode::Invalid] as $special) {
        $clone = clone $dumper;
        $items = ['first' => ['text', CatalogMode::Sale], 'last' => ['bad' => $special]];
        if ($native && (null !== symfony_rust_parameter_export($clone, $items, 12, \PHP_INT_MAX) || $state($clone) !== $state($dumper))) {
            throw new LogicException('A declined export mutated the cache.');
        }
        $seen = false;
        try {
            $render($clone, $items, 12, $seen);
            throw new LogicException('Missing parameter exception.');
        } catch (InvalidArgumentException $e) {
            if (!$seen || !str_contains($e->getMessage(), '/items/last/bad') || ['text', 'first'] !== array_slice(array_keys($state($clone)), -2)) {
                throw new LogicException('Incorrect failure order.');
            }
        }
    }
    $value = 'first';
    $items = [&$value];
    foreach (['first', 'last'] as $value) {
        if (!str_contains($render($dumper, $items, 12, $seen), "'".$value."'") || $native && null !== symfony_rust_parameter_export($dumper, $items, 12, \PHP_INT_MAX)) {
            throw new LogicException('A referenced value was frozen.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $item = new stdClass();
        $clone = clone $dumper;
        $weak = WeakReference::create($item);
        $owner = WeakReference::create($clone);
        $items = ['name' => 'new'.$i, 'item' => $item];
        if ($native && null !== symfony_rust_parameter_export($clone, $items, 12, \PHP_INT_MAX)) {
            throw new LogicException('Unexpected object export.');
        }
        $render($clone, $items, 12, $seen);
        unset($item, $items, $clone);
        if ($weak->get() || $owner->get()) {
            throw new LogicException('A temporary parameter or dumper was retained.');
        }
    }
} else {
    throw new LogicException('Unknown parameter export phase.');
}

echo 'Parameter export checks passed ('.$phase.").\n";
