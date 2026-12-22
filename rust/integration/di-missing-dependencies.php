<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_diff as originalDiff;
use function array_keys as originalKeys;
use function symfony_rust_missing_alias as missingAlias;
use function symfony_rust_missing_dependencies as missingDependencies;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_missing_dependencies') || $native !== \function_exists('symfony_rust_missing_alias')) {
    throw new \LogicException('Unexpected conditional dependency backend.');
}

$pass = new RemoveMissingDependenciesPass();
$builder = new ContainerBuilder();
$tag = 'container.remove_if_missing';
$builder->register('source');
$builder->register('first')->addTag($tag, ['service' => 'source'])->addTag($tag, ['service' => 'first']);
$builder->register('last')->addTag($tag, ['service' => 'first']);
if ('override' === ($argv[2] ?? null)) {
    function array_diff(array $array, array ...$arrays): array
    {
        ++$GLOBALS['diffs'];

        return originalDiff($array, ...$arrays);
    }

    function array_keys(array $array, mixed ...$args): array
    {
        ++$GLOBALS['keys'];

        return originalKeys($array, ...$args);
    }

    $GLOBALS['keys'] = $GLOBALS['diffs'] = 0;
    $pass->process($builder);
    if (3 !== $GLOBALS['keys'] || 3 !== $GLOBALS['diffs'] || $builder->getRemovedIds()) {
        throw new \LogicException('The namespace overrides must observe all three tags.');
    }
    echo "Conditional dependency namespace checks passed.\n";

    return;
}

$pass->process($builder);
if ($native) {
    $missing = ['service' => ['no', 'missing']];
    $rows = ['first' => [$missing], 'last' => [['class' => RemoveMissingDependenciesPass::class]]];
    if ([1, 'first', $missing] !== missingDependencies($builder, $rows, -1)
        || [2, 'last', null] !== missingDependencies($builder, $rows, 1)
        || true !== missingDependencies($builder, $rows, 2)
        || false !== missingDependencies($builder, ['last' => $rows['last']], -1)
        || null !== missingDependencies($builder, $rows + ['invalid' => [['bad' => null]]], -1)
        || null !== missingDependencies($builder, $rows, -2) || null !== missingDependencies($builder, $rows, 3)
        || null !== missingDependencies(new class extends ContainerBuilder {}, $rows, -1)
    ) {
        throw new \LogicException('Unexpected validation result or conditional position.');
    }
    $aliases = [new Alias('first'), new Alias('source'), new class('last') extends Alias {}];
    unset($aliases[1]);
    if ([1, 0] !== missingAlias($aliases, 'first', 0) || [0, 2, true] !== missingAlias($aliases, 'first', 1)
        || null !== missingAlias($aliases, 'last', 0) || true !== missingAlias($aliases, 'first', 3)
        || null !== missingAlias($aliases, 'first', -1) || null !== missingAlias($aliases, 'first', 4)
    ) {
        throw new \LogicException('Unexpected position in a sparse alias snapshot.');
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $builder = new ContainerBuilder();
    $name = 0 === $i % 2 ? (string) $i : 'item.'.$i;
    $builder->register('consumer')->addTag($tag, ['service' => 'link']);
    $builder->register($name)->addTag($tag, ['service' => 'missing']);
    $builder->setAlias('link', $name);
    $pass->process($builder);
    if ($builder->hasDefinition($name) || $builder->hasAlias('link') || $builder->hasDefinition('consumer') || 3 !== \count($builder->getCompiler()->getLog())) {
        throw new \LogicException('The next sweep missed a removal.');
    }
    $builder->register('missing');
    $builder->register($name)->addTag($tag, ['service' => ['other', 'missing']]);
    $pass->process($builder);
    if (!$builder->hasDefinition($name)) {
        throw new \LogicException('The pass retained stale service availability.');
    }
}

if ($native) {
    foreach (['processTagged', 'remove'] as $method) {
        if (true !== ((new \ReflectionMethod($pass, $method))->getStaticVariables()['enabled'] ?? null)) {
            throw new \LogicException('Missing native selection in '.$method);
        }
    }
}
echo "Conditional dependencies completed 4096 iterations.\n";
