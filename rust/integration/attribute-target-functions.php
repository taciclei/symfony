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
    use function class_exists as isLoaded;
    use function get_parent_class as parentName;
    use function lcfirst as lowerFirst;

    function installAttributeOverrides(): void
    {
        function lcfirst(string $text): string
        {
            $GLOBALS['trace'][] = $text;

            return lowerFirst($text);
        }

        function class_exists(string $name, bool $autoload = true): bool
        {
            $GLOBALS['trace'][] = 'exists '.$name;

            return isLoaded($name, $autoload);
        }

        function get_parent_class(string $name): string|false
        {
            $GLOBALS['trace'][] = 'parent '.$name;

            return parentName($name);
        }
    }
}

namespace {
    use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
    use Symfony\Component\DependencyInjection\Compiler\RegisterAutoconfigureAttributesPass;
    use Symfony\Component\DependencyInjection\ContainerBuilder;

    $preloaded = class_exists(AttributeAutoconfigurationPass::class, false) && class_exists(RegisterAutoconfigureAttributesPass::class, false);
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    class AttributeBase
    {
    }

    class AttributeParent extends AttributeBase
    {
    }

    class AttributeLeaf extends AttributeParent
    {
    }

    class_alias(AttributeLeaf::class, 'AttributeAlias');

    $callback = static function ($definition, $attribute, ReflectionClass|ReflectionMethod $site) {};
    $other = static function ($definition, $attribute, object $site) {};
    $mode = $argv[1];
    $observed = [];
    for ($i = 0; $i < 4; ++$i) {
        $trace = [];
        if ((0 === $i && 'early' === $mode) || (1 === $i && 'builtin' !== $mode && 'early' !== $mode)) {
            Symfony\Component\DependencyInjection\Compiler\installAttributeOverrides();
        }
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(AttributeBase::class, 0 === $i && 'partial' === $mode ? $other : $callback);
        $pass = new AttributeAutoconfigurationPass();
        $pass->process($container);
        $method = new ReflectionMethod($pass, 'findConfigurators');
        $map = [AttributeBase::class => ['configured']];
        if (0 === $i && 'alias' === $mode) {
            $map[AttributeLeaf::class] = [];
        }
        $result = $method->invokeArgs($pass, [&$map, 'AttributeAlias']);
        $observed[] = [$trace, array_keys($map), $result];
    }

    echo json_encode([$preloaded, $observed], \JSON_THROW_ON_ERROR);
}
