<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ArgumentEmission;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

use function symfony_rust_constructor_arguments as constructorArguments;
use function symfony_rust_service_methods as serviceMethods;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_constructor_arguments') || $native !== \function_exists('symfony_rust_service_methods')) {
    throw new \LogicException('Unexpected argument backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$item = new Variable('item');
$definition = new Definition('Cart', [$item, 42, \PHP_INT_MIN]);
for ($i = 0; $i < 2; ++$i) {
    if ('new \Cart($item, 42, -9223372036854775807-1)' !== $emit($definition)) {
        throw new \LogicException('The first and subsequent calls must emit the same expression.');
    }
}
if (!$native) {
    return;
}

if (['$item'] !== constructorArguments($dumper, [$item], 0)
    || 1 !== constructorArguments($dumper, [$item, 42], 0)
    || 3 !== constructorArguments($dumper, [$item, 42, new Reference('missing', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)], 0)
    || null !== constructorArguments($dumper, [$item, 42, new Definition('Page')], 0)
) {
    throw new \LogicException('A missing binding must not hide an unsupported argument.');
}

// The byte limit applies both while looking up PHP call sites and while rendering.
$limit = 1 << 20;
$calls = [['prepare', [\PHP_INT_MIN]]];
$line = "        \$x->prepare(-9223372036854775807-1);\n";
foreach ([-1, 0, 1] as $delta) {
    $name = str_repeat('a', $limit - 4 + $delta);
    $variable = str_repeat('s', $limit - \strlen($line) + 1 + $delta);
    if (($delta > 0 ? null : 1) !== constructorArguments($dumper, [$name => 42], 0)
        || ($delta > 0 ? null : [$name.': 42']) !== constructorArguments($dumper, [$name => 42], 63)
        || ($delta > 0 ? null : 65) !== serviceMethods($dumper, $calls, $variable, 0)
        || ($delta > 0 ? null : str_replace('$x', '$'.$variable, $line)) !== serviceMethods($dumper, $calls, $variable, 127)
    ) {
        throw new \LogicException('Inconsistent argument output limit.');
    }
}
