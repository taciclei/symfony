<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\InstanceSharing;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_instance_guard as instanceGuard;
use function symfony_rust_instance_sharing as instanceSharing;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_sharing')
    || $native !== \function_exists('symfony_rust_instance_guard')
) {
    throw new \LogicException('Unexpected sharing backend.');
}

$builder = new ContainerBuilder();
$builder->register('cart', \stdClass::class)->setPublic(true)->setProperty('order', new Reference('order'));
$builder->register('order', \stdClass::class)->setPublic(true)->setProperty('cart', new Reference('cart'));
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'SharingContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options) || !str_contains($code, "if (isset(\$container->services['cart']))")) {
    throw new \LogicException('Unexpected circular output.');
}

if ($native) {
    $definition = new Definition(\stdClass::class);
    $direct = "        return \$container->services['cart'] = ";
    $slot = "\$container->services['cart']";
    $local = '        $instance = ';
    $circular = new \ReflectionProperty($dumper, 'circularReferences');
    $circular->setValue($dumper, ['cart' => null]);
    if (false !== instanceSharing($dumper, 'cart', $definition, true, false, false)
        || [$direct, $slot] !== instanceSharing($dumper, 'cart', $definition, true, false, true)
        || [$local, $slot] !== instanceSharing($dumper, 'cart', $definition, false, false, true)
        || ['        return ', null] !== instanceSharing($dumper, 'cart', $definition, true, true, true)
        || null !== instanceSharing($dumper, 'unknown', $definition, true, false, true)
        || null !== instanceSharing($dumper, 'cart', new class extends Definition {}, true, false, true)
        || null !== instanceSharing($dumper, 'cart', $definition, true, false, 1)
    ) {
        throw new \LogicException('Unexpected instance plan.');
    }

    $circular->setValue($dumper, ['cart' => false]);
    $calls = new \ReflectionProperty(Definition::class, 'calls');
    $wither = false;
    $last = ['configure', []];
    $rows = ['unused' => [], 'first' => ['withName', ['shop'], &$wither], 'last' => $last];
    unset($rows['unused']);
    $calls->setValue($definition, $rows);
    if ([$local, $slot, $last] !== instanceSharing($dumper, 'cart', $definition, true, false, true)) {
        throw new \LogicException('Unexpected circular plan.');
    }
    $wither = true;
    if ([$local, null, $last] !== instanceSharing($dumper, 'cart', $definition, false, false, true)) {
        throw new \LogicException('Unexpected wither plan.');
    }

    $calls->setValue($definition, [['withName', [], true], new \ArrayObject()]);
    if (null !== instanceSharing($dumper, 'cart', $definition, true, false, true)) {
        throw new \LogicException('Unexpected method delegation.');
    }
    foreach ([true, false] as $simple) {
        $return = $simple ? 'return ' : '';
        $expected = "\n        if (isset($slot)) {\n            return $slot;\n        }\n\n        $return$slot = \$instance;\n";
        if ($expected !== instanceGuard($slot, $simple) || null !== instanceGuard([], $simple)) {
            throw new \LogicException('Unexpected reentry guard.');
        }
    }
}
