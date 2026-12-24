<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ConstructorArguments;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_constructor_arguments as constructorArguments;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_constructor_arguments')) {
    throw new \LogicException('Unexpected argument backend.');
}

$builder = new ContainerBuilder();
$builder->setParameter('sizes', [3, 2, 1]);
$builder->register('catalog', \stdClass::class)->setPublic(true);
$builder->register('page', \stdClass::class)->setPublic(true)->setProperty('value', 1);
$builder->compile();
$builder->setAlias('shop', 'catalog');
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$custom = new class('shop') extends Reference {
    public int $calls = 0;

    public function __toString(): string
    {
        ++$this->calls;

        return parent::__toString();
    }
};
$arguments = [1, -0.0, 'book', [0, false], new Reference('shop'), 'enabled' => true];
$expected = ['1', '-0.0', "'book'", '[0, false]', "(\$container->services['catalog'] ??= new \\stdClass())", 'enabled: true'];
$definition = new Definition('Cart', $arguments);
$emit($definition);
if ($native) {
    $lazy = (new \ReflectionClass(Reference::class))->newLazyGhost(static function () {
        throw new \LogicException('Unexpected lazy initialization.');
    });
    $number = 4;
    $holes = [1, 2, 3];
    unset($holes[1]);
    $deep = 1;
    for ($i = 0; $i < 34; ++$i) {
        $deep = [$deep];
    }
    foreach ([[], $holes, [&$number], [$custom], [$lazy], ['%sizes%'], [[3, 2, 1]], $deep, array_fill(0, 4097, 0)] as $fallback) {
        if (null !== constructorArguments($dumper, $fallback, 63)) {
            throw new \LogicException('Expected PHP to render these arguments.');
        }
    }
    $sites = constructorArguments($dumper, $arguments, 0);
    if (!\is_int($sites) || $expected !== constructorArguments($dumper, $arguments, $sites)) {
        throw new \LogicException('Unexpected native constructor arguments.');
    }
}

for ($i = 0; $i < 512; ++$i) {
    $direct = 0 !== $i % 4;
    $arguments[4] = $direct ? new Reference('shop') : $custom;
    $arguments[0] = $i;
    $definition->setArguments($arguments);
    $expected[0] = (string) $i;
    if ('new \Cart('.implode(', ', $expected).')' !== $emit($definition)
        || ($native && $direct && $expected !== constructorArguments($dumper, $arguments, $sites))
    ) {
        throw new \LogicException('Arguments changed between constructor calls.');
    }
}
if (128 !== $custom->calls) {
    throw new \LogicException('Unexpected number of user callbacks.');
}
