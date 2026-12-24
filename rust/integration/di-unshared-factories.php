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

use function array_map as mapLines;
use function symfony_rust_unshared_factory as unsharedFactory;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_unshared_factory')) {
    throw new \LogicException('Unexpected factory backend.');
}

$page = (new Definition(\stdClass::class))->setShared(false);
if ($native) {
    if (false !== unsharedFactory($page, 'page', false)
        || false !== unsharedFactory($page, 'slot', false, 'abc')
        || null !== unsharedFactory(new class extends Definition {}, 'page', true)
        || null !== unsharedFactory(null, 'page', true)
        || null !== unsharedFactory($page, [], true)
        || null !== unsharedFactory($page, "a\nb", false)
        || null !== unsharedFactory($page, "a\0b", true)
        || null !== unsharedFactory($page, 'page', 1)
        || null !== unsharedFactory($page, 'slot', true, [])
        || null !== unsharedFactory($page, 'slot', true, str_repeat('a', 1048576))
    ) {
        throw new \LogicException('Unexpected factory decision.');
    }

    for ($i = 0; $i < 512; ++$i) {
        $page->setPublic(0 === $i % 2)->setLazy(0 === $i % 3);
        $slot = '$container->factories'.($page->isPublic() ? '' : "['service_container']")."['page']";
        $flag = $page->isLazy() ? ', $lazyLoad = true' : '';
        $body = "a$i\n0\n\n\xFF\0\n";
        $closure = "        $slot = function (\$container$flag) {\n    a$i\n0\n\n    \xFF\0\n        };\n\n        return $slot(\$container);\n";
        if ($slot !== unsharedFactory($page, 'page', true)
            || $closure !== unsharedFactory($page, $slot, true, $body)
        ) {
            throw new \LogicException('Incorrect unshared factory.');
        }
    }
}

$builder = new ContainerBuilder();
$builder->register('first', \stdClass::class)->setPublic(true)->setShared(false);
$builder->register('second', \stdClass::class)->setPublic(true)->setShared(false);
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['build_time' => 1234567890];
$expected = $dumper->dump($options);
if (!\function_exists(__NAMESPACE__.'\array_map')) {
    function array_map(?callable $callback, array $array, array ...$arrays): array
    {
        return mapLines($callback, $array, ...$arrays);
    }
}
if ($native && null !== unsharedFactory($page, 'slot', false, 'a')) {
    throw new \LogicException('Ignored an override during binding.');
}
if ($expected !== $dumper->dump($options)) {
    throw new \LogicException('Unstable factory output.');
}
