<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Argument;

use Symfony\Component\DependencyInjection\Compiler\RemoveUnusedDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_keys as originalKeys;
use function symfony_rust_connected_definitions as connectedDefinitions;
use function symfony_rust_definition_references as definitionReferences;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installClosureObserver(): void
{
    function array_keys(array $values): array
    {
        ++$GLOBALS['writes'];

        return originalKeys($values);
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_connected_definitions') || $native !== \function_exists('symfony_rust_definition_references')) {
    throw new \LogicException('Unexpected retention backend.');
}

$writes = 0;
$pass = new RemoveUnusedDefinitionsPass();
for ($i = 0; $i < 128; ++$i) {
    if (('early' === $argv[2] && 0 === $i) || ('late' === $argv[2] && 64 === $i)) {
        installClosureObserver();
    }
    $builder = new ContainerBuilder();
    $builder->register('dead');
    $builder->register('kept');
    $builder->register('weak');
    $builder->register('private')->setProperty('p', new Reference('kept'));
    $ref = new Reference('private');
    $weak = new Reference('weak', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
    $root = $builder->register('root')->setPublic(true)->setArguments([$ref, $ref, $weak, new Reference('missing')]);
    if ($native) {
        if (['private', 'private', 'missing'] !== definitionReferences($root)
            || ['service_container' => true, 'kept' => true, 'private' => true, 'root' => true] !== connectedDefinitions($builder)
        ) {
            throw new \LogicException('Unexpected connected definitions.');
        }
    }

    $pass->process($builder);
    if (['dead' => true, 'weak' => true] !== $builder->getRemovedIds() || !$builder->hasDefinition('kept')) {
        throw new \LogicException('Unexpected retained services.');
    }
    if ($native && true !== connectedDefinitions($builder)) {
        throw new \LogicException('Expected a fully connected graph.');
    }
    $root->addArgument(new ServiceClosureArgument($ref));
    if ($native && (null !== connectedDefinitions($builder) || null !== definitionReferences($root))) {
        throw new \LogicException('Expected PHP to run the closure setter.');
    }
    $pass->process($builder);
}
if (('early' === $argv[2] ? 128 : 0) !== $writes) {
    throw new \LogicException('Unexpected closure setter calls.');
}

if (!$native) {
    return;
}

$custom = new class('target') extends Reference {
    public function getInvalidBehavior(): int
    {
        throw new \LogicException('Unexpected user callback.');
    }
};
$deep = $ref;
for ($i = 0; $i < 64; ++$i) {
    $deep = [$deep];
}
foreach ([$custom, $deep, unserialize(serialize($ref)), new \stdClass()] as $value) {
    if (null !== definitionReferences(new Definition(null, [$ref, $value]))) {
        throw new \LogicException('Expected the whole definition to be delegated.');
    }
}
if (null !== connectedDefinitions(null) || null !== definitionReferences($builder)) {
    throw new \LogicException('Unexpected invalid plan.');
}
