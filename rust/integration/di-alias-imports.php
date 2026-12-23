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

use function symfony_rust_alias_imports as aliasImports;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== function_exists('symfony_rust_alias_imports')) {
    throw new LogicException('Unexpected alias import backend.');
}

$builder = new ContainerBuilder();
if (!function_exists('is_string')) {
    $aliases = ['first' => new Alias('target')];
    if ('rust' === $argv[1] && null !== aliasImports($builder, $aliases)) {
        throw new LogicException('An unavailable setter function must keep the PHP path.');
    }
    try {
        $builder->addAliases($aliases);
        throw new LogicException('Expected the original PHP error.');
    } catch (Error $e) {
        if ('Call to undefined function is_string()' !== $e->getMessage() || $builder->getAliases()) {
            throw $e;
        }
    }

    return;
}

if ('rust' !== $argv[1]) {
    return;
}

if (!class_exists(Alias::class, false)) {
    if (null !== aliasImports($builder, ['first' => 'target']) || class_exists(Alias::class, false)) {
        throw new LogicException('The planner must leave autoloading to setAlias().');
    }
}

$one = new Alias('target', true);
$items = ['one' => $one, 'gap' => new Alias('old'), -1 => new Alias('-01'), '01' => new Alias('1')];
unset($items['gap']);
if (true !== aliasImports($builder, $items) || $builder->getAliases()) {
    throw new LogicException('Expected a read-only union decision.');
}
$builder->addAliases($items);
if ($items !== $builder->getAliases() || true !== aliasImports($builder, $items)
    || false !== aliasImports($builder, ['one' => new Alias('changed')])
    || false !== aliasImports($builder, ['other' => 'target'])) {
    throw new LogicException('Expected identity checks and ordered replacements.');
}

$builder->register('service', stdClass::class);
$builder->removeAlias('one');
if (false !== aliasImports($builder, ['service' => $one]) || false !== aliasImports($builder, ['one' => $one])) {
    throw new LogicException('Definitions and removed IDs require ordered writes.');
}

$ghost = (new ReflectionClass(Alias::class))->newLazyGhost(static function () {
    throw new LogicException('Unexpected alias initialization.');
});
$custom = new class('target') extends Alias {
    public function __toString(): string
    {
        throw new LogicException('Unexpected alias cast.');
    }
};
$builder->register('nested', stdClass::class)->addArgument(new stdClass());
foreach ([['ghost' => $ghost], ['custom' => $custom], ['ref' => &$one], ['invalid' => false], ['nested' => $one], ['self' => 'self'], [0 => new Alias('0')], ["bad\nid" => 'next']] as $invalid) {
    if (null !== aliasImports($builder, $invalid)) {
        throw new LogicException('Expected the original setter loop.');
    }
}

if (null !== aliasImports(null, []) || null !== aliasImports($builder, null)
    || null !== aliasImports(new class extends ContainerBuilder {}, $items)) {
    throw new LogicException('Only exact builders and arrays are eligible.');
}
