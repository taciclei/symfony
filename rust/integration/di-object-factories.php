<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ObjectFactories;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

use function symfony_rust_object_factory as objectFactory;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_object_factory')) {
    throw new \LogicException('Unexpected object factory backend.');
}

$builder = new ContainerBuilder();
$builder->register('maker', \stdClass::class)->setPublic(true)->setSynthetic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$factory = new Definition('Factory');
$storage = new \SplObjectStorage();
$storage[$factory] = new Variable('local');
(new \ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
$remote = new Reference('maker');
if ($native) {
    $custom = new class('maker') extends Reference {
        public function __toString(): string
        {
            throw new \LogicException('Unexpected reference lookup.');
        }
    };
    if ('$local->build(' !== objectFactory($dumper, [$factory, 'build'], 63)
        || "(\$container->services['maker'] ?? \$container->get('maker', 1))->create(" !== objectFactory($dumper, [$remote, 'create'], 63)
        || '$container->__invoke(' !== objectFactory($dumper, [new Reference('service_container'), '__invoke'], 63)
        || null !== objectFactory($dumper, [$custom, 'make'], 63)
        || null !== objectFactory($dumper, [clone $factory, 'make'], 63)
        || null !== objectFactory($dumper, ['StaticFactory', 'create'], 63)
        || null !== objectFactory($dumper, [$factory], 63)
        || null !== objectFactory($dumper, [$factory, ''], 63)
    ) {
        throw new \LogicException('Unexpected native object factory.');
    }
}

$page = new Definition('Page');
for ($i = 0; $i < 512; ++$i) {
    $storage[$factory] = new Variable('maker'.$i);
    $local = 0 === $i % 2;
    $method = 0 === $i % 3 ? 'create' : '__invoke';
    $page->setFactory([$local ? $factory : $remote, $method])->setArguments([$i, 'active' => true]);
    $target = $local ? '$maker'.$i : "(\$container->services['maker'] ?? \$container->get('maker', 1))";
    if ($target.'->'.$method.'('.$i.', active: true)' !== $emit($page)) {
        throw new \LogicException('Stale factory mapping.');
    }
}

$weak = \WeakReference::create($factory);
unset($storage[$factory], $factory);
if (null !== $weak->get()) {
    throw new \LogicException('Retained factory.');
}
