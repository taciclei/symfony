<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\CircularServices;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_circular_methods as circularMethods;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_circular_methods')) {
    throw new \LogicException('Unexpected circular service backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'addServiceMethodCalls'))->getClosure($dumper);
$shared = new \ReflectionProperty($dumper, 'sharesBeforeSetup');
$definition = new Definition();
if ($native) {
    $wither = [['copy', [], true]];
    if (["        \$instance->start();\n", false] !== circularMethods($dumper, [['start', []]], $definition, 'id', 255)
        || !\is_int(circularMethods($dumper, $wither, $definition, 'id', 0))
        || null !== circularMethods($dumper, $wither, $definition, "a\nb", 255)
        || null !== circularMethods($dumper, $wither, new class extends Definition {}, 'id', 255)
        || null !== circularMethods($dumper, [['call']], $definition, 'id', 255)
        || null !== circularMethods($dumper, [['call', [new Reference('opt', 4)]]], $definition, 'id', 255)
    ) {
        throw new \LogicException('Unexpected native circular service.');
    }
}

for ($i = 0; $i < 512; ++$i) {
    $shared->setValue($dumper, false);
    $id = 'page.'.$i;
    $scope = $i % 2 ? 'services' : 'privates';
    $definition->setPublic((bool) ($i % 2))->setMethodCalls([])
        ->addMethodCall('first', [$i], true)
        ->addMethodCall('second', ['n' => $i], true)
        ->addMethodCall('finish', []);
    $expected = "        \$instance = \$instance->first($i);\n        \$container->{$scope}['$id'] = \$instance = \$instance->second(n: $i);\n        \$instance->finish();\n";
    if ($native && [$expected, true] !== circularMethods($dumper, $definition->getMethodCalls(), $definition, $id, 255)) {
        throw new \LogicException('Incorrect native assignment.');
    }
    if ($emit($definition, 'instance', $id) !== $expected || !$shared->getValue($dumper)) {
        throw new \LogicException('Stale circular service.');
    }
}
$weak = \WeakReference::create($definition);
unset($definition);
if (null !== $weak->get()) {
    throw new \LogicException('Retained definition.');
}
