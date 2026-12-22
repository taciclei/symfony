<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\PreloadClasses;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_preload_classes as preloadClasses;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_preload_classes')) {
    throw new \LogicException('Unexpected preload backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$classes = new \ReflectionMethod($dumper, 'getClasses');
$leaf = (new Definition('\\Maker\\'))->addTag('42', ['class' => '0'])->setFactory(['\\Build\\', 'make']);
$outer = (new Definition('\\Item\\'))->addTag('42', ['class' => 'Maker'])->setFactory($leaf);
if ($native && (null !== preloadClasses($dumper, $outer, 63) || null !== preloadClasses([], $outer, 63))) {
    throw new \LogicException('Invalid or uninitialized dumper accepted.');
}

(new \ReflectionProperty($dumper, 'preloadTags'))->setValue($dumper, ['42']);
$expected = ['Maker', 'Item', '0', 'Maker', 'Build'];
if ($native && (7 !== preloadClasses($dumper, $outer, 0) || $expected !== preloadClasses($dumper, $outer, 63))) {
    throw new \LogicException('Incorrect native preload order.');
}
foreach ([false, true] as $change) {
    if ($change) {
        $leaf->setFactory(new Reference('other'));
        array_pop($expected);
    }
    if ($expected !== $classes->invoke($dumper, $outer, 'item') || ($native && $expected !== preloadClasses($dumper, $outer, 63))) {
        throw new \LogicException('Stale preload list.');
    }
}

if ($native) {
    $plain = new Definition('Cached');
    $raw = new \ReflectionProperty(Definition::class, 'factory');
    $raw->setValue($plain, '\\Helper\\::create::again');
    if (62 !== preloadClasses($dumper, $plain, 0) || ['Cached', 'Helper'] !== preloadClasses($dumper, $plain, 63)) {
        throw new \LogicException('Unexpected string factory.');
    }

    $ghost = (new \ReflectionClass(Definition::class))->newLazyGhost(static function () {
        throw new \LogicException('Unexpected lazy initialization.');
    });
    $deep = new Definition('Leaf');
    for ($i = 0; $i < 256; ++$i) {
        $deep = (new Definition())->setFactory($deep);
    }
    $loop = new Definition('Loop');
    $loop->setFactory($loop);
    foreach ([$ghost, $deep, $loop, new class extends Definition {}, (new Definition())->addTag('42'), (new Definition())->addTag('42', ['class' => 1])] as $tail) {
        $outer->setFactory($tail);
        if (null !== preloadClasses($dumper, $outer, 63)) {
            throw new \LogicException('Incomplete chain accepted.');
        }
    }
    $loop->setFactory(null);
    if (['Leaf'] !== $classes->invoke($dumper, $deep, 'deep')) {
        throw new \LogicException('Deep fallback failed.');
    }
}
