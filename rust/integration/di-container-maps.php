<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Dumper;

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function symfony_rust_alias_entries as aliasEntries;
use function var_export as exportValue;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_alias_entries')) {
    throw new \LogicException('Unexpected alias backend.');
}

$builder = new class extends ContainerBuilder {
    public array $provided = [];

    public function getAliases(): array
    {
        return $this->provided;
    }
};
$builder->compile();
$dumper = new PhpDumper($builder);
$add = new \ReflectionMethod($dumper, 'addAliases');
$render = static function (array $aliases) use ($builder, $dumper, $add): string {
    $builder->provided = $aliases;

    return $add->invoke($dumper);
};
$visible = ['middle' => new Alias('service'), 'entry' => new Alias('middle')];
$hidden = ['entry' => (new Alias('service'))->setDeprecated('app', '1', '')];
if ('ordinary' === $phase) {
    $rows = "            'entry' => 'service',\n            'middle' => 'service',\n";
    if ("        \$this->aliases = [\n".$rows."        ];\n" !== $render($visible)) {
        throw new \LogicException('Unexpected generated alias rows.');
    }
    if ($native) {
        ksort($visible);
        if ($rows !== aliasEntries($visible) || '' !== aliasEntries($hidden) || '' !== aliasEntries([])) {
            throw new \LogicException('Missing native alias entries.');
        }
        $visible['middle'] = new Alias('other');
        if (str_replace("'service'", "'other'", $rows) !== aliasEntries($visible)) {
            throw new \LogicException('A resolved target escaped its dump.');
        }
        foreach ([null, false, ['item' => 'id'], [new Alias('service')], ['item' => new Alias("a\nb")], ['item' => new Alias("a\0b")], ['a' => new Alias('b'), 'b' => new Alias('a')]] as $unsupported) {
            if (null !== aliasEntries($unsupported)) {
                throw new \LogicException('Expected PHP alias handling.');
            }
        }
        $custom = new class('app') extends Alias {
            public function __toString(): string
            {
                throw new \LogicException('Unexpected application callback.');
            }
        };
        if (null !== aliasEntries(['a' => new Alias('b'), 'b' => $custom])) {
            throw new \LogicException('A custom alias was read directly.');
        }
    }

    $calls = 0;
    $class = new \ReflectionClass(Alias::class);
    $lazy = $class->newLazyGhost(static function (Alias $alias) use (&$calls): void {
        ++$calls;
        $alias->__construct('service');
    });
    $map = ['entry' => $lazy];
    if (($native && null !== aliasEntries($map)) || $calls || !$class->isUninitializedLazyObject($lazy)) {
        throw new \LogicException('Premature alias initialization.');
    }
    if (!str_contains($render($map), "'entry' => 'service'") || 1 !== $calls) {
        throw new \LogicException('Lazy alias resolution failed.');
    }

    return;
}

if ('late' === $phase) {
    $render($visible);
} elseif ('deprecated' === $phase) {
    $render($hidden);
} elseif ('empty' === $phase) {
    $render([]);
}

if ('sort' === $phase) {
    function ksort(array &$entries): bool
    {
        $entries = ['from.sort' => new Alias('sorted')];

        return true;
    }

    if (!str_contains($render($visible), "'from.sort' => 'sorted'")) {
        throw new \LogicException('The application sort was skipped.');
    }

    return;
}

if ($phase) {
    function var_export(mixed $value, bool $return = false): string
    {
        return exportValue('override.'.$value, $return);
    }
}
$expected = 'late' === $phase ? "'entry' => 'service'" : "'override.entry' => 'override.service'";
if (!str_contains($render($visible), $expected)) {
    throw new \LogicException('Unexpected alias export binding for '.$phase);
}
