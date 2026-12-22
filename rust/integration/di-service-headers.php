<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceHeaders;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_service_header as serviceHeader;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_header')) {
    throw new \LogicException('Unexpected service header backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$service = new \ReflectionMethod($dumper, 'addService');
$map = new \ReflectionProperty($dumper, 'serviceIdToMethodNameMap');
$id = "item.*/\0\xff";
$definition = (new Definition('Item'))->addError('unavailable');
if ($native && null !== serviceHeader($dumper, $id, $definition, 7)) {
    throw new \LogicException('Uninitialized dumper read.');
}

foreach ([false, true] as $files) {
    $dumper->dump();
    (new \ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, $files);
    $map->setValue($dumper, [$id => 'getItem2Service']);
    if ($native) {
        $lazy = (new \ReflectionClass(Definition::class))->newLazyGhost(static function () {
            throw new \LogicException('Definition initialized too early.');
        });
        if (($files ? 3 : 1) !== serviceHeader($dumper, $id, $definition, 0)
            || 4 !== serviceHeader($dumper, $id, new Definition(str_repeat('A', 29)), 3)
            || null !== serviceHeader($dumper, 'unreserved', $definition, 7)
            || null !== serviceHeader($dumper, $id, $lazy, 7)
            || null !== serviceHeader($dumper, $id, new class('Item') extends Definition {}, 7)
            || null !== serviceHeader($dumper, $id, new Definition(str_repeat('A', 4097)), 7)
            || null !== serviceHeader($dumper, $id, new Definition(str_repeat('A', 35).'ENV_price'), 7)
            || null !== serviceHeader($dumper, $id, (new Definition())->setFactory('make'), 7)
            || null !== serviceHeader($dumper, $id, (new Definition('Item'))->setDeprecated('shop', '1.0', ''), 7)
            || null !== serviceHeader($dumper, [], $definition, 7)
        ) {
            throw new \LogicException('Invalid service header fallback or binding state.');
        }
    }

    for ($i = 0; $i < 128; ++$i) {
        $definition->setShared((bool) ($i & 1))->setPublic((bool) ($i & 2))->setAutowired((bool) ($i & 4))->setLazy((bool) ($i & 8));
        $definition->setClass($i & 16 ? '%app.*/%' : '\\\\Shop\\Item');
        $definition->clearTag('container.hot_path');
        if ($i & 32) {
            $definition->addTag('container.hot_path');
        }
        $star = $i & 64 ? '*' : '';
        (new \ReflectionProperty($dumper, 'docStar'))->setValue($dumper, $star);
        $split = $files && !($i & 32);
        $file = $split ? 'getItem2Service.php' : null;
        $visibility = $i & 2 ? 'public' : 'private';
        $shared = $i & 1 ? ' shared' : '';
        $wired = $i & 4 ? ' autowired' : '';
        $return = $i & 16 ? 'object A %app.*\/% instance' : '\Shop\Item';
        $method = $split ? 'public static function do' : 'protected static function getItem2Service';
        $extra = $split || ($i & 8) ? ', $lazyLoad = true' : '';
        $expected = "\n    /*$star\n     * Gets the $visibility 'item.*\\/\0\xff'$shared$wired service.\n     *\n     * @return $return\n     */\n    $method(\$container$extra)\n    {\n";
        [$path, $code] = $service->invoke($dumper, $id, $definition);
        if ($path !== $file || !str_starts_with($code, $expected)
            || ($native && [$file, $expected, 'getItem2Service'] !== serviceHeader($dumper, $id, $definition, 7))
        ) {
            throw new \LogicException('Invalid service header output.');
        }
    }
    $definition->setClass('Item')->clearTag('container.hot_path');
}
