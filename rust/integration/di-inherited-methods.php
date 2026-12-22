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

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function strtolower as lowerName;
use function symfony_rust_inherited_methods as inheritedMethods;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

class ParentMethods
{
    private function hidden()
    {
    }

    protected function getPageService()
    {
    }
}

final class LocalMethods extends ParentMethods
{
    private function Own()
    {
    }
}

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_inherited_methods')) {
    throw new \LogicException('Unexpected inherited method backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$initialize = new \ReflectionMethod($dumper, 'initializeMethodNamesMap');
$used = new \ReflectionProperty($dumper, 'usedMethodNames');
$read = static function (string $class) use ($dumper, $initialize, $used): array {
    $initialize->invoke($dumper, $class);

    return $used->getValue($dumper);
};

if ('ordinary' === $phase) {
    $classes = [Container::class, ContainerBuilder::class, ParentMethods::class, LocalMethods::class, \ArrayObject::class, \stdClass::class];
    foreach ($classes as $class) {
        $expected = [];
        foreach ((new \ReflectionClass($class))->getMethods() as $method) {
            $expected[lowerName($method->getName())] = true;
        }
        if ($read($class) !== $expected || ($native && inheritedMethods($class) !== $expected)) {
            throw new \LogicException('Unexpected reflection order for '.$class);
        }
    }
    if ($native) {
        $calls = 0;
        $loader = static function () use (&$calls): void {
            ++$calls;
        };
        spl_autoload_register($loader, true, true);
        try {
            foreach ([null, 42, [], new \stdClass(), 'UnknownDumperClass', \Closure::class] as $unsupported) {
                if (null !== inheritedMethods($unsupported)) {
                    throw new \LogicException('Expected PHP reflection.');
                }
            }
        } finally {
            spl_autoload_unregister($loader);
        }
        if ($calls) {
            throw new \LogicException('Native lookup initiated autoloading.');
        }
        $copy = inheritedMethods(LocalMethods::class);
        unset($copy['own']);
        if (!isset(inheritedMethods(LocalMethods::class)['own'])) {
            throw new \LogicException('The inherited method map escaped its dump.');
        }
    }

    return;
}

if ('late' === $phase) {
    $read(LocalMethods::class);
} elseif ('empty' === $phase) {
    $read(\stdClass::class);
}

if ($phase) {
    function strtolower(string $name): string
    {
        return 'custom_'.lowerName($name);
    }
}
$prefix = 'late' === $phase ? '' : 'custom_';
if ([$prefix.'own' => true, $prefix.'getpageservice' => true] !== $read(LocalMethods::class)) {
    throw new \LogicException('Unexpected namespace binding for '.$phase);
}
if (!isset($read(\Closure::class)[$prefix.'__invoke'])) {
    throw new \LogicException('A fallback changed the original namespace binding.');
}
