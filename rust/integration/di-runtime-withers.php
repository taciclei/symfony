<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

final class RuntimeWitherProbe
{
    public array $values = [];

    public function append(mixed $value): void
    {
        $this->values[] = $value;
    }

    public function replace(mixed $value): self
    {
        $clone = clone $this;
        $clone->append($value);

        return $clone;
    }
}

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && (!function_exists('symfony_rust_runtime_withers') || !function_exists('symfony_rust_runtime_setter'))) {
    throw new LogicException('Missing native method call support.');
}

$builder = new ContainerBuilder();
$builder->register('probe', RuntimeWitherProbe::class)
    ->setShared(false)
    ->addMethodCall('append', ['start'])
    ->addMethodCall('replace', [1], true)
    ->addMethodCall('append', [null]);
if (['start', 1, null] !== $builder->get('probe')->values) {
    throw new LogicException('Unexpected service setup.');
}

if ('roots' === $phase) {
    $flags = [true, false, null, '0', '', '1', -1, 0, 0.0, 0.5, [], [null]];
    foreach ($flags as $flag) {
        $first = ['replace', [], true];
        $last = ['append', ['last']];
        $calls = [-8 => &$first, '003' => ['replace', [], &$flag], 9 => $last];
        if ($native && [$flag ? '003' : -8, $last] !== symfony_rust_runtime_withers($calls)) {
            throw new LogicException('Wrong replacement key or trailing row.');
        }
    }
    $calls = [['append', []], ['replace', [], true], ['append', []]];
    unset($calls[0]);
    if ($native && ([1, $calls[2]] !== symfony_rust_runtime_withers($calls)
        || null !== symfony_rust_runtime_withers([['replace', [], true], new ArrayObject()])
        || null !== symfony_rust_runtime_withers([])
        || null !== symfony_rust_runtime_withers(false))) {
        throw new LogicException('Unexpected sparse or invalid method scan.');
    }
} elseif ('live' === $phase) {
    $value = 3;
    if ($native) {
        foreach ([[], [null, false, 1.5, -2], ['hello', "\0test"]] as $arguments) {
            if (!symfony_rust_runtime_setter($builder, ['append', $arguments])) {
                throw new LogicException('A direct call was expected.');
            }
        }
        foreach ([['%name%', 'suffix'], ['100%%'], [new Reference('probe'), 'suffix']] as $arguments) {
            if (false !== symfony_rust_runtime_setter($builder, ['append', $arguments])) {
                throw new LogicException('Expected unconditional resolution.');
            }
        }
        $missing = new Reference('missing', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $lazy = new Reference('probe', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        foreach ([[&$value], [[1, 2]], ['value' => 'abc'], [$missing], ['%name%', $lazy], [new class('probe') extends Reference {}]] as $arguments) {
            if (null !== symfony_rust_runtime_setter($builder, ['append', $arguments])) {
                throw new LogicException('A dynamic argument bypassed resolution.');
            }
        }
        $custom = new ContainerBuilder(new class extends ParameterBag {});
        foreach ([$custom, new class extends ContainerBuilder {}] as $other) {
            if (null !== symfony_rust_runtime_setter($other, ['append', [1]])) {
                throw new LogicException('An override could be skipped.');
            }
        }
    }
    $builder->setParameter('label', 'before');
    $builder->getDefinition('probe')->addMethodCall('append', ['%label%']);
    foreach (['before', 'after'] as $name) {
        $builder->setParameter('label', $name);
        if (['start', 1, null, $name] !== $builder->get('probe')->values) {
            throw new LogicException('Stale service or parameter.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($mask = 0; $mask < 4096; ++$mask) {
        $calls = [];
        $key = null;
        for ($i = 0; $i < 12; ++$i) {
            if ($mask & (1 << $i)) {
                $calls[] = ['replace', [$i], true];
                $key = $i;
            } else {
                $calls[] = ['append', [$i]];
            }
        }
        if ($native && [$key, $calls[11]] !== symfony_rust_runtime_withers($calls)) {
            throw new LogicException('Wrong publication position.');
        }
        $builder->getDefinition('probe')->setMethodCalls($calls);
        $item = $builder->get('probe');
        $weak = WeakReference::create($item);
        if (range(0, 11) !== $item->values) {
            throw new LogicException('Incorrect setter order.');
        }
        unset($item);
        if (null !== $weak->get()) {
            throw new LogicException('Leaked replacement.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown method call phase.');
}

echo "Runtime wither checks passed ($phase).\n";
