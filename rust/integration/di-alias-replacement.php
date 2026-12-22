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
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_alias_order as aliasOrder;
use function symfony_rust_alias_replacement as aliasReplacement;
use function uasort as originalSort;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installAliasSorter(): void
{
    function uasort(array &$values, callable $callback): bool
    {
        ++$GLOBALS['sorts'];
        if (3 !== \count($values)) {
            throw new \LogicException('The callback must see all aliases.');
        }

        return originalSort($values, static fn ($a, $b) => -$callback($a, $b));
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_alias_order') || $native !== \function_exists('symfony_rust_alias_replacement')) {
    throw new \LogicException('Unexpected alias backend.');
}

$sorts = 0;
$pass = new ReplaceAliasByActualDefinitionPass();
for ($i = 0; $i < 128; ++$i) {
    if (('early' === $argv[2] && 0 === $i) || ('late' === $argv[2] && 64 === $i)) {
        installAliasSorter();
    }
    $builder = new ContainerBuilder();
    $target = $builder->register('target');
    $builder->setAlias('legacy', 'target')->setPublic(true)->setDeprecated('app/old', '1.0', '');
    $builder->setAlias('primary', 'target')->setPublic(true);
    $builder->setAlias('extra', 'target');
    $ref = new Reference('target');
    $root = $builder->register('user')->setArguments([$ref, ['key' => $ref]]);
    if ($native && 'plain' === $argv[2]) {
        $ordered = aliasOrder($builder->getAliases());
        if (['primary', 'extra', 'legacy'] !== array_keys($ordered) || $ordered['primary'] !== $builder->getAlias('primary')) {
            throw new \LogicException('Unexpected alias order.');
        }
    }

    $pass->process($builder);
    $id = 'early' === $argv[2] ? 'legacy' : 'primary';
    if ($target !== $builder->getDefinition($id) || $id !== (string) $root->getArgument(0) || $id !== (string) $root->getArgument(1)['key']
        || 2 !== \count($builder->getCompiler()->getLog())
    ) {
        throw new \LogicException('Unexpected alias replacement.');
    }
}
if (('early' === $argv[2] ? 128 : 0) !== $sorts) {
    throw new \LogicException('Unexpected sorter binding.');
}
if (!$native) {
    return;
}

$custom = new class('target') extends Alias {
    public function isDeprecated(): bool
    {
        throw new \LogicException('Unexpected alias callback.');
    }
};
if (null !== aliasOrder([$custom]) || null !== aliasOrder([new \stdClass()])) {
    throw new \LogicException('Unexpected custom alias order.');
}
$input = ['key' => $ref, -5 => 0, 8 => $ref];
$map = ['target' => 'primary'];
if ([1, 'key', 'target', 'primary', 1] !== aliasReplacement($input, $map, 0)
    || [0, 8, 'target', 'primary', 1] !== aliasReplacement($input, $map, 1)
    || true !== aliasReplacement($input, [], 0)
    || null !== aliasReplacement($input, $map, 4)
    || null !== aliasReplacement($input, $map, -1)
    || null !== aliasReplacement([$ref], ['target' => []], 0)
    || null !== aliasReplacement(null, $map, 0)
) {
    throw new \LogicException('Unexpected alias cursor.');
}
