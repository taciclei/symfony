<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler {
    use function array_map as mapRules;
    use function class_implements as implementedTypes;
    use function class_parents as parentTypes;
    use function strtolower as lowerName;
    use function uasort as sortTags;

    function installAutoconfigurationOverrides(): void
    {
        function class_implements(...$arguments): array|false
        {
            ++$GLOBALS['interfaceCalls'];

            return implementedTypes(...$arguments);
        }

        function class_parents(...$arguments): array|false
        {
            ++$GLOBALS['parentCalls'];

            return parentTypes(...$arguments);
        }

        function strtolower(string $name): string
        {
            ++$GLOBALS['nameCalls'];

            return lowerName($name);
        }

        function array_map(...$arguments): array
        {
            ++$GLOBALS['mapCalls'];

            return mapRules(...$arguments);
        }

        function uasort(array &$values, callable $compare): bool
        {
            ++$GLOBALS['sortCalls'];

            return sortTags($values, $compare);
        }
    }
}

namespace {
    use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
    use Symfony\Component\DependencyInjection\ContainerBuilder;

    $preloaded = class_exists(ResolveInstanceofConditionalsPass::class, false);
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    interface RuleContract
    {
    }

    class RuleSource implements RuleContract
    {
    }

    class RuleService extends RuleSource
    {
    }

    $observed = [];
    for ($i = 0; $i < 4; ++$i) {
        if ((0 === $i && 'early' === $argv[1]) || (1 === $i && 'late' === $argv[1])) {
            Symfony\Component\DependencyInjection\Compiler\installAutoconfigurationOverrides();
        }
        $interfaceCalls = $parentCalls = $nameCalls = $mapCalls = $sortCalls = 0;
        $container = new ContainerBuilder();
        foreach ([RuleSource::class, RuleContract::class] as $key) {
            $container->registerForAutoconfiguration($key)->addTag('rule', ['key' => $key]);
        }
        $container->register('client', RuleService::class)->setAutoconfigured(true);
        (new ResolveInstanceofConditionalsPass())->process($container);
        $tags = $container->getDefinition('client')->getTag('rule');
        $observed[] = [$interfaceCalls, $parentCalls, $nameCalls, $mapCalls, $sortCalls, array_column($tags, 'key')];
    }

    echo json_encode([$preloaded, $observed], \JSON_THROW_ON_ERROR);
}
