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
    use function array_diff as builtinDiff;
    use function preg_match as builtinMatch;

    function installAutowiringOverrides(): void
    {
        function preg_match($pattern, $subject, &$matches = null, ...$arguments): int|false
        {
            ++$GLOBALS['matchCalls'];

            return builtinMatch($pattern, $subject, $matches, ...$arguments);
        }

        function array_diff(...$arguments): array
        {
            ++$GLOBALS['diffCalls'];

            return builtinDiff(...$arguments);
        }
    }
}

namespace Symfony\Component\DependencyInjection\Attribute {
    use function preg_replace as builtinReplace;

    function installTargetOverride(): void
    {
        function preg_replace(...$arguments): string|array|null
        {
            ++$GLOBALS['replaceCalls'];

            return builtinReplace(...$arguments);
        }
    }
}

namespace {
    use Symfony\Component\DependencyInjection\Attribute\Target;
    use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
    use Symfony\Component\DependencyInjection\ContainerBuilder;
    use Symfony\Component\DependencyInjection\TypedReference;

    $preloaded = class_exists(AutowirePass::class, false) && class_exists(Target::class, false);
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    $diffCalls = $matchCalls = $replaceCalls = 0;
    $container = new ContainerBuilder();
    $container->register('stdClass', stdClass::class);
    $pass = new AutowirePass();
    (new ReflectionProperty($pass, 'container'))->setValue($pass, $container);
    $lookup = new ReflectionMethod($pass, 'getAutowiredReference');
    $index = new ReflectionMethod($pass, 'populateAutowiringAlias');
    $target = new Target('Hello-World');
    $type = new TypedReference('stdClass|null', 'stdClass|null');
    $limit = ini_get('pcre.backtrack_limit');
    $observed = [];
    for ($i = 0; $i < 6; ++$i) {
        if ((0 === $i && 'early' === $argv[1]) || (1 === $i && 'late' === $argv[1])) {
            Symfony\Component\DependencyInjection\Compiler\installAutowiringOverrides();
            Symfony\Component\DependencyInjection\Attribute\installTargetOverride();
        }
        if (2 === $i) {
            preg_match('/./u', "\xff");
        }
        if (3 === $i) {
            ini_set('pcre.backtrack_limit', '100');
        }
        $before = preg_last_error();
        $parsed = $target->getParsedName();
        $index->invoke($pass, 'stdClass $helloWorld');
        $service = $lookup->invoke($pass, $type, true);
        $after = preg_last_error();
        ini_set('pcre.backtrack_limit', $limit);
        $observed[] = [$diffCalls, $matchCalls, $replaceCalls, $before, $after, $parsed, (string) $service];
    }

    echo json_encode([$preloaded, $observed], \JSON_THROW_ON_ERROR);
}
