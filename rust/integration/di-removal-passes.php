<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\RemoveAbstractDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\RemovePrivateAliasesPass;

use function stripos as originalStripos;
use function symfony_rust_abstract_removal as abstractRemoval;
use function symfony_rust_alias_removal as aliasRemoval;
use function symfony_rust_plain_abstract as plainAbstract;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_abstract_removal') || $native !== \function_exists('symfony_rust_alias_removal') || $native !== \function_exists('symfony_rust_plain_abstract')) {
    throw new \LogicException('Unexpected removal backend.');
}

$definitions = new RemoveAbstractDefinitionsPass();
$aliases = new RemovePrivateAliasesPass();
$builder = new ContainerBuilder();
if ('override' === ($argv[2] ?? null)) {
    function stripos(string $haystack, string $needle, int $offset = 0): int|false
    {
        if ('env_' === $needle) {
            if (str_starts_with($haystack, 'Removed service "first"')) {
                $GLOBALS['builder']->getDefinition('later')->setAbstract(true);
            }
            if (str_starts_with($haystack, 'Removed service "private"')) {
                $GLOBALS['builder']->getAlias('next')->setPublic(true);
            }
            if (str_ends_with($haystack, 'sentinel')) {
                ++$GLOBALS['reads'];
            }
        }

        return originalStripos($haystack, $needle, $offset);
    }

    $GLOBALS['reads'] = 0;
    $builder->register('first')->setAbstract(true);
    $builder->register('later')->addArgument(str_repeat('a', 48).'sentinel');
    $builder->setAlias('private', 'source');
    $builder->setAlias('next', 'source');
    $definitions->process($builder);
    $aliases->process($builder);
    if (1 !== $GLOBALS['reads'] || ['first', 'later', 'private'] !== array_keys($builder->getRemovedIds())) {
        throw new \LogicException('A namespace override must observe the full traversal.');
    }
    echo "Removal namespace checks passed.\n";

    return;
}

$builder->register('warmup')->setAbstract(true);
$definitions->process($builder);
if ($native) {
    $snapshot = [new Definition(), (new Definition())->setAbstract(true), new class extends Definition {}];
    if ([2, 1] !== abstractRemoval($snapshot, 0) || [0, 2, true] !== abstractRemoval($snapshot, 2) || true !== abstractRemoval($snapshot, 3)) {
        throw new \LogicException('Unexpected position in a packed snapshot.');
    }
    if (null !== abstractRemoval($snapshot, -1) || null !== abstractRemoval($snapshot, 4) || null !== abstractRemoval(false, 0) || null !== aliasRemoval(null, [], 0)) {
        throw new \LogicException('Invalid removal input was accepted.');
    }
    $message = 'Removed service "item"; reason: private alias.';
    if ([0, 'item', $message] !== aliasRemoval($builder, ['item' => new Alias('target')], 0)) {
        throw new \LogicException('Expected an ordinary private alias log entry.');
    }
    $marker = str_repeat('z', 40).'EnV_';
    $ref = 'text';
    if (!plainAbstract($builder, (array) new Definition(null, [['x' => 1]]))
        || plainAbstract($builder, [[$marker => 1]]) || plainAbstract($builder, [[$marker]]) || plainAbstract($builder, [&$ref])
        || plainAbstract($builder, [new Definition()]) || plainAbstract(new class extends ContainerBuilder {}, [])
    ) {
        throw new \LogicException('Unexpected environment shortcut.');
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $builder = new ContainerBuilder();
    $name = 0 === $i % 2 ? (string) $i : 'item.'.$i;
    $builder->register($name)->setAbstract(true);
    $builder->register('kept');
    $builder->setAlias('removed', 'kept');
    $builder->setAlias('visible', 'kept')->setPublic(true);
    $definitions->process($builder);
    $aliases->process($builder);
    if ($builder->hasDefinition($name) || $builder->hasAlias('removed') || !$builder->hasAlias('visible') || 2 !== \count($builder->getCompiler()->getLog())) {
        throw new \LogicException('The service snapshot changed.');
    }
}

if ($native) {
    foreach ([$definitions, $aliases] as $pass) {
        if (true !== ((new \ReflectionMethod($pass, 'process'))->getStaticVariables()['enabled'] ?? null)) {
            throw new \LogicException('Missing native selection for '.$pass::class);
        }
    }
}
echo "Removal passes completed 4096 iterations.\n";
