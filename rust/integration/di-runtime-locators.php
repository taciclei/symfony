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
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_runtime_locators')) {
    throw new LogicException('Unexpected locator support.');
}

$builder = new ContainerBuilder();
$builder->set('item', $item = new stdClass());
if ('roots' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $values = $refs = $types = [];
        $size = $i % 33;
        for ($j = 0; $j < $size; ++$j) {
            $key = match ($i % 6) {
                0, 1 => $j,
                2 => -$j - 1,
                3 => 7 * $j,
                4 => "key\0\xff".$j,
                default => $j % 2 ? '0'.$j : $j,
            };
            if (1 === $i % 6 && 0 === $j % 3) {
                $values[$key] = null;
                unset($values[$key]);
                continue;
            }
            $entry = match (($i + $j) % 4) {
                0 => new TypedReference('item', "Type\0".$j),
                1 => new Reference('item'),
                2 => null,
                default => [$j],
            };
            $values[$key] = $entry;
            $refs[$key] = [$entry, null];
            $types[$key] = $entry instanceof TypedReference ? $entry->getType() : '?';
        }
        $locator = $builder->resolveServices(new ServiceLocatorArgument($values));
        if ($types !== $locator->getProvidedServices() || count($values) !== count($locator)) {
            throw new LogicException('Wrong types or key order.');
        }
        if ($native && [$refs, $types] !== symfony_rust_runtime_locators($values)) {
            throw new LogicException('Wrong native locator rows.');
        }
        if ($values) {
            $key = array_key_last($values);
            if (($values[$key] instanceof Reference ? $item : $values[$key]) !== $locator->get((string) $key)) {
                throw new LogicException('The last key resolved to the wrong value.');
            }
        }
    }
} elseif ('live' === $phase) {
    $ref = new TypedReference('item', 'Original');
    $value = 1;
    $values = [&$ref, [&$value]];
    $locator = $builder->resolveServices(new ServiceLocatorArgument($values));
    $plan = $native ? symfony_rust_runtime_locators($values) : [[[$ref, null], [[&$value], null]], ['Original', '?']];
    $ref = new Reference('missing');
    $value = 2;
    if (['Original', '?'] !== $locator->getProvidedServices() || $item !== $locator->get('0')
        || [2] !== $locator->get('1') || !$plan[0][0][0] instanceof TypedReference || [[2], null] !== $plan[0][1]) {
        throw new LogicException('Outer and nested references must have different lifetimes.');
    }
    $custom = new class('item', 'Custom') extends TypedReference {
        public int $reads = 0;

        public function getType(): string
        {
            ++$this->reads;

            return parent::getType();
        }
    };
    if ($native && (null !== symfony_rust_runtime_locators([new Reference('item'), $custom])
        || null !== symfony_rust_runtime_locators([new stdClass()]) || null !== symfony_rust_runtime_locators(null))) {
        throw new LogicException('The locator must defer custom entries to PHP.');
    }
    for ($i = 0; $i < 4096; ++$i) {
        $builder->set('item', $next = new stdClass());
        $typed = $builder->resolveServices(new ServiceLocatorArgument([$custom]));
        if ($next !== $locator->get('0') || ['Custom'] !== $typed->getProvidedServices() || $i + 1 !== $custom->reads) {
            throw new LogicException('A stale service or duplicate getter was observed.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $ref = new TypedReference('item', 'Lifetime'.$i);
        $weak = WeakReference::create($ref);
        $locator = $builder->resolveServices(new ServiceLocatorArgument(['bound' => $ref]));
        unset($ref);
        if (!$weak->get() || $item !== $locator->get('bound')) {
            throw new LogicException('Lost a captured reference.');
        }
        unset($locator);
        if (null !== $weak->get()) {
            throw new LogicException('The locator retained a released reference.');
        }
    }
} else {
    throw new InvalidArgumentException($phase);
}

echo "Locator checks passed ($phase).\n";
