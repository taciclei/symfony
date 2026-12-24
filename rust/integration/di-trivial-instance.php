<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Dumper;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_trivial_instance as trivialInstance;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_trivial_instance')) {
    throw new \LogicException('Unexpected private service backend.');
}
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$inline = (new \ReflectionMethod($dumper, 'isTrivialInstance'))->getClosure($dumper);

if ('ordinary' === $phase) {
    $class = new \ReflectionClass(Definition::class);
    $lazy = $class->newLazyGhost(static function (Definition $service): void {
        $service->setFile('boot.php');
    });
    $custom = new class extends Definition {
        public function isSynthetic(): bool
        {
            throw new \LogicException('Unexpected application callback.');
        }
    };
    $argument = 99;
    $referenced = new Definition('Cart', [&$argument]);
    if ($native) {
        foreach ([
            [true, new Definition()],
            [true, new Definition('Cart', [0, '0', new Parameter('missing')])],
            [true, (new Definition())->setFile('0')],
            [true, (new Definition())->setLazy(true)->addError('invalid')],
            [false, (new Definition())->setConfigurator('boot')],
            [false, new Definition('Cart', [[0, 1, 2, 3]])],
            [1, new Definition('Cart', [2, true, [-1 => 0.5]])],
            [0, new Definition('Cart', [[[1]]])],
        ] as [$expected, $service]) {
            if ($expected !== trivialInstance($service)) {
                throw new \LogicException('Unexpected native constructor decision.');
            }
        }
        foreach ([null, new \stdClass(), new ChildDefinition('base'), $lazy, $custom, $referenced] as $unsupported) {
            if (null !== trivialInstance($unsupported)) {
                throw new \LogicException('Expected PHP definition inspection.');
            }
        }
        foreach ([\NAN, 'book', '%title%', new Reference('service'), ['name' => 1], [\NAN]] as $value) {
            if (null !== trivialInstance(new Definition('Cart', [$value]))) {
                throw new \LogicException('Expected PHP argument inspection.');
            }
        }
        $unset = \Closure::bind(static function (Definition $service, string $field): void {
            unset($service->$field);
        }, null, Definition::class);
        foreach (['errors', 'lazy', 'file', 'properties', 'arguments', 'calls', 'factory', 'synthetic', 'configurator', 'deprecation'] as $field) {
            $service = new Definition();
            $unset($service, $field);
            if (null !== trivialInstance($service)) {
                throw new \LogicException('Read an uninitialized field.');
            }
        }
    }

    if (!$class->isUninitializedLazyObject($lazy) || $inline($lazy) || !$inline($referenced)) {
        throw new \LogicException('Unexpected constructor state.');
    }
    $argument = new Reference('missing');
    if ($inline($referenced)) {
        throw new \LogicException('Stale argument reference.');
    }

    return;
}

$arguments = match ($phase) {
    'early' => null,
    'empty' => [false, '0', []],
    'setup' => [1, 2, 3, 4],
    'late' => [1],
    'nested' => [[[1]]],
};
if (null !== $arguments) {
    $inline(new Definition('Cart', $arguments));
}
if ($phase) {
    function var_export(mixed $value, bool $return = false): string
    {
        static $count = 0;

        return (string) ++$count;
    }
}

// Only an exported value or integer array key binds the original PHP call.
$bound = \in_array($phase, ['late', 'nested'], true);
$service = new Definition('Cart', [77]);
if ($native && null !== trivialInstance($service)) {
    throw new \LogicException('A custom export function requires PHP.');
}
if ($bound !== $inline($service)) {
    throw new \LogicException('Unexpected constructor export binding for '.$phase);
}
