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
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_extension_merge')) {
    throw new LogicException('Missing extension merge support.');
}

$builder = new ContainerBuilder();
$pass = new MergeExtensionConfigurationPass();
$one = $builder->register('one');
$two = $builder->register('two');
$alias = $builder->setAlias('link', 'one');
$definitions = $builder->getDefinitions();
$aliases = $builder->getAliases();
if ('roots' === $phase) {
    if ($native && [] !== symfony_rust_extension_merge($builder, $definitions, $aliases)) {
        throw new LogicException('A stable map needs no restoration.');
    }
    $displaced = $builder->setAlias('one', 'new');
    $added = $builder->register('link');
    $builder->removeDefinition('two');
    $builder->register('new');
    $changes = [['one' => $one, 'two' => $two], ['link' => $alias]];
    if ($native && $changes !== symfony_rust_extension_merge($builder, $definitions, $aliases)) {
        throw new LogicException('Wrong service or alias order.');
    }
    $builder->addDefinitions($changes[0]);
    $builder->addAliases($changes[1]);
    $pass->process($builder);
    if ($builder->getAlias('link') !== $alias || $builder->getDefinition('one') !== $one || $builder->getDefinition('two') !== $two || $builder->getRemovedIds()) {
        throw new LogicException('Incorrect restored service.');
    }
} elseif ('live' === $phase) {
    $reference = new Definition();
    $custom = new class('one') extends Alias {};
    $lazy = (new ReflectionClass(Alias::class))->newLazyGhost(static function () {
        throw new LogicException('Unexpected initialization.');
    });
    $displaced = $builder->register('one');
    $builder->setDefinition('two', $displaced);
    if ($native && (null !== symfony_rust_extension_merge($builder, $definitions, $aliases)
        || null !== symfony_rust_extension_merge($builder, ['one' => &$reference], [])
        || null !== symfony_rust_extension_merge($builder, ["bad\nid" => $reference], [])
        || null !== symfony_rust_extension_merge($builder, ['service' => new stdClass()], [])
        || null !== symfony_rust_extension_merge($builder, [], ['link' => $custom])
        || null !== symfony_rust_extension_merge($builder, [], ['link' => $lazy])
        || null !== symfony_rust_extension_merge($builder, ['link' => $reference], $aliases)
        || null !== symfony_rust_extension_merge(new class extends ContainerBuilder {}, [], [])
        || null !== symfony_rust_extension_merge(null, [], []))
    ) {
        throw new LogicException('Expected original setters.');
    }
    $builder->register('one');
    if ($native && null !== symfony_rust_extension_merge($builder, ['one' => $one], [])) {
        throw new LogicException('Dropping the last owner could call a destructor.');
    }
    $pass->process($builder);
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $before = $builder->getDefinitions();
        $next = $builder->register('one');
        $weak = WeakReference::create($next);
        $changes = $native ? symfony_rust_extension_merge($builder, $before, $aliases) : [['one' => $one], []];
        if ([['one' => $one], []] !== $changes) {
            throw new LogicException('Reused a previous service plan.');
        }
        $builder->addDefinitions($changes[0]);
        unset($next, $changes);
        if (null !== $weak->get()) {
            throw new LogicException('A displaced definition survived its last owner.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown extension merge phase.');
}

echo "Extension merge checks passed ($phase).\n";
