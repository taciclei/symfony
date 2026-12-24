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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function preg_match as matchPattern;
use function symfony_rust_private_ids as privateIds;
use function symfony_rust_removed_entries as removedEntries;
use function symfony_rust_synthetic_entries as syntheticEntries;
use function var_export as exportValue;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
foreach (['symfony_rust_private_ids', 'symfony_rust_removed_entries', 'symfony_rust_synthetic_entries'] as $name) {
    if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists($name)) {
        throw new \LogicException('Unexpected service ID backend.');
    }
}

$builder = new class extends ContainerBuilder {
    public ?array $past = null;

    public function getRemovedIds(): array
    {
        return $this->past ?? parent::getRemovedIds();
    }
};
$builder->compile();
$dumper = new PhpDumper($builder);
(new \ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, false);
$synthetic = static function (array $map) use ($dumper): string {
    (new \ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, $map);

    return (new \ReflectionMethod($dumper, 'addSyntheticIds'))->invoke($dumper);
};
$removed = static function (array $ids) use ($builder, $dumper): string {
    $builder->past = array_fill_keys($ids, true);

    return (new \ReflectionMethod($dumper, 'addRemovedIds'))->invoke($dumper);
};

$external = (new Definition())->setSynthetic(true);
$private = new Definition();
$anonymous = '.32_row~abc_123';
if ('ordinary' === $phase) {
    $calls = 0;
    $class = new \ReflectionClass(Definition::class);
    $lazy = $class->newLazyGhost(static function (Definition $definition) use (&$calls): void {
        ++$calls;
        $definition->setSynthetic(true);
    });
    $custom = new class extends Definition {
        public function isSynthetic(): bool
        {
            throw new \LogicException('Unexpected synthetic check.');
        }

        public function isPublic(): bool
        {
            throw new \LogicException('Unexpected visibility check.');
        }
    };
    if ($native) {
        $map = ['service_container' => $external, 'shop' => $external, 'item' => $private, '.hidden' => $private];
        $past = ['old' => true, 'item' => false];
        if ("            'shop' => true,\n" !== syntheticEntries($map)
            || ['old' => true, 'item' => true] !== privateIds($past, $map) || $past['item']
            || "            'shop' => true,\n" !== removedEntries([$anonymous, 'shop'], false)
            || "    '".$anonymous."' => true,\n" !== removedEntries([$anonymous], true)
        ) {
            throw new \LogicException('Unexpected service ID table.');
        }

        $flag = false;
        $ref = ['item' => &$flag];
        if (null !== privateIds($ref, $map) || $flag) {
            throw new \LogicException('Wrote through a reference before accepting the whole table.');
        }
        foreach ([['a' => $private, 'b' => $lazy], ['a' => $private, 'b' => $custom], [1 => $external], ['bad' => null]] as $unsupported) {
            if (null !== syntheticEntries($unsupported) || null !== privateIds([], $unsupported)) {
                throw new \LogicException('Expected PHP service inspection.');
            }
        }
        foreach ([[5], ["a\nb"], ["a\0b"], ['key' => 'value']] as $unsupported) {
            if (null !== removedEntries($unsupported, true) || null !== removedEntries($unsupported, false)) {
                throw new \LogicException('Expected PHP identifier export.');
            }
        }

        matchPattern('//u', "\xff");
        if (null !== removedEntries(['old'], false) || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
            throw new \LogicException('Lost the previous PCRE error.');
        }
    }
    if ($calls || !$class->isUninitializedLazyObject($lazy) || !str_contains($synthetic(['lazy' => $lazy]), "'lazy' => true,") || 1 !== $calls) {
        throw new \LogicException('Unexpected lazy object initialization.');
    }
    if (!str_contains($removed(['old']), "'old' => true,") || \PREG_NO_ERROR !== preg_last_error()) {
        throw new \LogicException('Missing PHP pattern match.');
    }

    return;
}

if ('empty' === $phase) {
    $synthetic([]);
    $removed([]);
} elseif ('hidden' === $phase) {
    $synthetic(['service_container' => $external]);
    $removed([$anonymous]);
} elseif ('late' === $phase) {
    $synthetic(['item' => $external]);
    $removed(['old']);
} elseif ('external' === $phase) {
    $synthetic(['item' => $external]);
}

if ($phase) {
    function var_export(mixed $value, bool $return = false): string
    {
        return exportValue('custom.'.$value, $return);
    }

    function preg_match(string $pattern, string $id): int
    {
        return (int) ('filtered' === $id);
    }
}

$prefix = \in_array($phase, ['late', 'external'], true) ? '' : 'custom.';
$matchBound = \in_array($phase, ['late', 'hidden'], true);
$source = $removed(['filtered', 'book', $anonymous]);
if (!str_contains($synthetic(['page' => $external]), "'".$prefix."page' => true,")
    || !str_contains($source, "'".$prefix."book' => true,")
    || $matchBound !== str_contains($source, "'".$prefix."filtered' => true,")
    || $matchBound === str_contains($source, $anonymous)
) {
    throw new \LogicException('Unexpected service ID function binding for '.$phase);
}
