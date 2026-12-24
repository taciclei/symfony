<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

final class ReceiverProbe
{
    public function __construct(public int $id = 0)
    {
    }

    public function make(string $name): stdClass
    {
        return (object) ['name' => $name, 'factory' => $this->id];
    }

    public function configure(stdClass $item): void
    {
        $item->configured = $this->id;
    }

    public static function create(string $name): stdClass
    {
        return (object) ['name' => $name];
    }
}

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && (!function_exists('symfony_rust_runtime_receivers') || !function_exists('symfony_rust_runtime_arguments'))) {
    throw new LogicException('Unexpected runtime receiver support.');
}

$builder = new ContainerBuilder();
$bag = $builder->getParameterBag();
$builder->setParameter('class', ReceiverProbe::class);
$definition = $builder->register('probe', stdClass::class)
    ->setShared(false)
    ->setArguments(['literal'])
    ->setFactory(['%class%', 'create']);
if ('literal' !== $builder->get('probe')->name) {
    throw new LogicException('Unexpected initial product.');
}

if ('roots' === $phase) {
    $builder->set('source', $source = new ReceiverProbe(1));
    $builder->setAlias('alias', 'source');
    $builder->setAlias('old', (new Alias('source'))->setDeprecated('test/package', '1.0', 'The alias %alias_id% is deprecated.'));
    $builder->register('new', ReceiverProbe::class);
    $value = new Reference('source');
    $local = new ReceiverProbe(2);
    $other = new class extends ParameterBag {};
    if ($native) {
        foreach ([
            [new Reference('source'), [$source, 'make']],
            [new TypedReference('alias', ReceiverProbe::class), [$source, 'make']],
            [new Reference('old'), null],
            [new Reference('new'), 'new'],
            [new Reference('new', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE), null],
            [new Definition(ReceiverProbe::class), true],
            ['%class%', [ReceiverProbe::class, 'make']],
            ['%env(STRING)%', null],
            ['%class%Suffix', null],
            ['%missing%', null],
        ] as [$target, $expected]) {
            if ($expected !== symfony_rust_runtime_receivers($builder, $bag, [$target, 'make'], [])) {
                throw new LogicException('Unexpected receiver decision.');
            }
        }
        if ([$local, 'make'] !== symfony_rust_runtime_receivers($builder, $bag, [$value, 'make'], ['source' => $local])
            || null !== symfony_rust_runtime_receivers($builder, $other, [$value, 'make'], [])
            || null !== symfony_rust_runtime_receivers($builder, $bag, [&$value, 'make'], [])
            || null !== symfony_rust_runtime_receivers($builder, $bag, [$value], [])
            || null !== symfony_rust_runtime_receivers(new class extends ContainerBuilder {}, $bag, [$value, 'make'], [])) {
            throw new LogicException('Expected inline precedence or PHP resolution.');
        }
        $text = 'literal';
        $moved = [1, 2];
        next($moved);
        if (!symfony_rust_runtime_arguments($bag, []) || !symfony_rust_runtime_arguments($bag, [null, 1, false, 'literal'])
            || symfony_rust_runtime_arguments($other, []) || symfony_rust_runtime_arguments($bag, $moved)
            || symfony_rust_runtime_arguments($bag, [&$text]) || symfony_rust_runtime_arguments($bag, ['%class%'])
            || symfony_rust_runtime_arguments($bag, [$value]) || !symfony_rust_runtime_arguments($bag, ['name' => 1])
            || symfony_rust_runtime_arguments($bag, ['%name%' => 1])) {
            throw new LogicException('Unexpected positional argument decision.');
        }
    }
} elseif ('live' === $phase) {
    $definition->setFactory([new Reference('maker'), 'make'])->setConfigurator([new Reference('setup'), 'configure']);
    $builder->set('other', new ReceiverProbe(3));
    foreach ([1, 2, 1] as $id) {
        $builder->set('source', new ReceiverProbe($id));
        $builder->setAlias('maker', 'source');
        $builder->setAlias('setup', 2 === $id ? 'other' : 'maker');
        $item = $builder->get('probe');
        if ($id !== $item->factory || (2 === $id ? 3 : $id) !== $item->configured) {
            throw new LogicException('Reused a stale receiver.');
        }
    }
    $bag->deprecate('class', 'test/package', '1.0');
    if ($native && null !== symfony_rust_runtime_receivers($builder, $bag, ['%class%', 'create'], [])) {
        throw new LogicException('Deprecated parameter was bypassed.');
    }
} elseif ('lifetime' === $phase) {
    $definition->setFactory([new Reference('source'), 'make'])->setConfigurator([new Reference('source'), 'configure']);
    for ($i = 0; $i < 4096; ++$i) {
        $builder->set('source', $source = new ReceiverProbe($i));
        $weak = WeakReference::create($source);
        $item = $builder->get('probe');
        $builder->set('source', null);
        unset($source);
        if (null !== $weak->get() || $i !== $item->factory || $i !== $item->configured) {
            throw new LogicException('Stale or retained receiver.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown receiver phase.');
}

echo "Runtime receiver checks passed ($phase).\n";
