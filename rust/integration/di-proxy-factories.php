<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ProxyFactories;

use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\LazyServiceDumper;

use function symfony_rust_proxy_factory as proxyFactory;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Article
{
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_proxy_factory')) {
    throw new \LogicException('Unexpected lazy factory backend.');
}
$dumper = new LazyServiceDumper('shop');
$definition = new Definition(Article::class);
$ghost = 'self::make($container, $proxy)';
$proxy = 'self::make($container, false)';
if ($native) {
    $lazy = (new \ReflectionClass(Definition::class))->newLazyGhost(static function () {
        throw new \LogicException('Definition initialized too early.');
    });
    if (3 !== proxyFactory($dumper, $definition, 'page', $ghost, 0)
        || 4 !== proxyFactory($dumper, $definition, 'page', $proxy, 3)
        || null !== proxyFactory($dumper, $lazy, 'page', $proxy, 15)
        || null !== proxyFactory($dumper, new class(Article::class) extends Definition {}, 'page', $proxy, 15)
        || null !== proxyFactory($dumper, new Definition('Shop\Missing'), 'page', $proxy, 15)
        || null !== proxyFactory($dumper, $definition, 'page', str_repeat('x', 1 << 20), 15)
        || null !== proxyFactory($dumper, $definition, [], $proxy, 15)
    ) {
        throw new \LogicException('Invalid lazy factory fallback or binding state.');
    }
}

for ($i = 0; $i < 512; ++$i) {
    $definition->setShared(0 !== $i % 3)->setPublic(0 !== $i % 5);
    $factory = $i % 2 ? $proxy : $ghost;
    $id = "shop.'\\\0".$i;
    $code = $dumper->getProxyFactoryCode($definition, $id, $factory);
    if (!str_contains($code, $i % 2 ? '->newLazyProxy(' : '->newLazyGhost(')
        || ($native && proxyFactory($dumper, $definition, $id, $factory, 15) !== $code)
    ) {
        throw new \LogicException('Invalid proxy factory output.');
    }
}

// User metadata can have serialization hooks. PHP must retain control.
$definition->addTag('proxy', ['interface' => new \stdClass()]);
if ($native && null !== proxyFactory($dumper, $definition, 'page', $proxy, 15)) {
    throw new \LogicException('A non-string interface must stay in PHP.');
}
