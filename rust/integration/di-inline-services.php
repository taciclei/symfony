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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function str_starts_with as originalPrefix;
use function symfony_rust_inline_leaf as inlineLeaf;
use function symfony_rust_inline_roots as inlineRoots;
use function symfony_rust_inline_service as inlineService;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installInlinePrefixFunction(): void
{
    function str_starts_with(string $id, string $prefix): bool
    {
        if ('.autowire_inline.' === $prefix) {
            ++$GLOBALS['prefixChecks'];

            return 'public' === $id;
        }

        return originalPrefix($id, $prefix);
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_inline_service')
    || $native !== \function_exists('symfony_rust_inline_roots') || $native !== \function_exists('symfony_rust_inline_leaf')
) {
    throw new \LogicException('Unexpected inline backend.');
}

$prefixChecks = 0;
$pass = new InlineServiceDefinitionsPass();
for ($i = 0; $i < 128; ++$i) {
    if (('early' === $argv[2] && 0 === $i) || ('late' === $argv[2] && 64 === $i)) {
        installInlinePrefixFunction();
    }

    $builder = new ContainerBuilder();
    $graph = $builder->getCompiler()->getServiceReferenceGraph();
    $id = $i < 64 ? 'public' : 'private';
    $target = $builder->register($id)->setPublic($i < 64);
    $root = $builder->register('owner')->setArguments([$ref = new Reference($id)]);
    $graph->connect('owner', $root, $id, $target, $ref);
    if ($native && 'plain' === $argv[2]) {
        $idle = inlineRoots($builder, $builder, $graph, $builder->getDefinitions());
        if (($i < 64 ? ['owner', 'public'] : null) !== $idle
            || ($i < 64 ? false : 'owner') !== inlineService($graph, $id, $target, 'owner')
        ) {
            throw new \LogicException('Unexpected inline decision.');
        }
    }
    $pass->process($builder);
    $inline = $i >= 64 || 'early' === $argv[2];
    if (($inline ? $target : $ref) !== $root->getArgument(0) || ('public' === $id) !== $builder->hasDefinition($id)
        || (int) $inline !== \count($builder->getCompiler()->getLog())
    ) {
        throw new \LogicException('Unexpected inline replacement.');
    }
}
if (('early' === $argv[2] ? 128 : 0) !== $prefixChecks) {
    throw new \LogicException('Unexpected prefix binding.');
}

if (!$native) {
    return;
}

$custom = new class extends Definition {
    public function isLazy(): bool
    {
        throw new \LogicException('Unexpected callback.');
    }
};
if (null !== inlineService($graph, 'private', $custom, 'owner')
    || null !== inlineService(null, 'private', $target, 'owner')
    || null !== inlineRoots($builder, $builder, false, [])
    || null !== inlineRoots(new class extends ContainerBuilder {}, $builder, $graph, [])
    || !inlineLeaf(new Definition()) || inlineLeaf($custom) || inlineLeaf($root) || inlineLeaf(null)
) {
    throw new \LogicException('Unexpected inline fallback.');
}
