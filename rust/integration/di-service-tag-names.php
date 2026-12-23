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

use function array_keys as builtinKeys;
use function array_unique as builtinUnique;
use function array_values as builtinValues;
use function symfony_rust_service_tag_names as serviceTagNames;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \function_exists('symfony_rust_service_tag_names')) {
    throw new \LogicException('Unexpected tag backend.');
}

$builder = new ContainerBuilder();
$builder->register('first')->addTag('same')->addTag('used');
$builder->register('second')->addTag('same')->addTag('last');
$builder->findTaggedServiceIds('used');
$all = [0 => 'same', 1 => 'used', 3 => 'last'];
$unused = ['same', 'last'];
$binding = $argv[2] ?? null;
if (!\function_exists('array_diff')) {
    if ($native && null !== serviceTagNames($builder, true)) {
        throw new \LogicException('A missing array_diff must keep the original PHP error.');
    }
    if ($builder->findTags() !== $all) {
        throw new \LogicException('Listing all tags must still work.');
    }
    try {
        $builder->findUnusedTags();

        throw new \LogicException('Expected a missing function error.');
    } catch (\Error $e) {
        if (!str_contains($e->getMessage(), 'array_diff')) {
            throw $e;
        }
    }

    return;
}

if ($native && ($all !== serviceTagNames($builder, false) || $unused !== serviceTagNames($builder, true))) {
    throw new \LogicException('The native reader must support both lists.');
}

if (null !== $binding) {
    if ('empty' === $binding) {
        $empty = new ContainerBuilder();
        $empty->setDefinitions([]);
        $empty->findUnusedTags();
    } elseif ('list' === $binding) {
        $builder->findTags();
    } elseif ('late' === $binding) {
        $builder->findUnusedTags();
    }

    function array_keys(array $values): array
    {
        ++$GLOBALS['keysCalls'];

        return builtinKeys($values);
    }

    function array_unique(array $values): array
    {
        ++$GLOBALS['uniqueCalls'];

        return builtinUnique($values);
    }

    function array_values(array $values): array
    {
        ++$GLOBALS['valuesCalls'];

        return builtinValues($values);
    }

    $custom = new class extends Definition {
        public function getTags(): array
        {
            return ['tail' => []];
        }
    };
    $GLOBALS['keysCalls'] = $GLOBALS['uniqueCalls'] = $GLOBALS['valuesCalls'] = 0;
    if ($unused !== $builder->findUnusedTags()) {
        throw new \LogicException('Namespace lookup changed the first list.');
    }
    $builder->setDefinition('custom', $custom);
    if (['same', 'last', 'tail'] !== $builder->findUnusedTags()) {
        throw new \LogicException('Fallback changed the second list.');
    }
    $calls = [$GLOBALS['keysCalls'], $GLOBALS['uniqueCalls'], $GLOBALS['valuesCalls']];
    $expected = match ($binding) {
        'early' => [7, 2, 2],
        'empty' => [7, 0, 0],
        'list' => [0, 0, 2],
        'late' => [0, 0, 0],
    };
    if ($calls !== $expected) {
        throw new \LogicException('Unexpected tag function calls '.json_encode($calls));
    }

    return;
}

for ($i = 0; $i < 100; ++$i) {
    if ($all !== $builder->findTags() || $unused !== $builder->findUnusedTags()) {
        throw new \LogicException('Unexpected tag ordering.');
    }
}

if (!$native) {
    return;
}

$builder->getDefinition('second')->addTag('1')->addTag('01');
$builder->findTaggedServiceIds('1');
if (['same', 'last', '01'] !== serviceTagNames($builder, true)) {
    throw new \LogicException('Changes after the first lookup must be visible.');
}

$custom = new class extends ContainerBuilder {
    public function getDefinitions(): array
    {
        throw new \LogicException('The helper must not invoke a custom getter.');
    }
};
$builder->setDefinition('late', new class extends Definition {
    public function getTags(): array
    {
        throw new \LogicException('The helper must stop before a custom definition.');
    }
});
$ghost = (new \ReflectionClass(ContainerBuilder::class))->newLazyGhost(static function () {
    throw new \LogicException('The helper must not initialize a lazy builder.');
});
if (null !== serviceTagNames($builder, false) || null !== serviceTagNames($builder, true)
    || null !== serviceTagNames($custom, false) || null !== serviceTagNames($ghost, true)
    || null !== serviceTagNames(null, true) || null !== serviceTagNames(new ContainerBuilder(), 1)) {
    throw new \LogicException('Unexpected native tag selection.');
}
