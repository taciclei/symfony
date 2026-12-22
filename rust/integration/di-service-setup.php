<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceSetup;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_service_configurator as serviceConfigurator;
use function symfony_rust_service_methods as serviceMethods;
use function symfony_rust_service_properties as serviceProperties;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_properties')
    || $native !== \function_exists('symfony_rust_service_methods') || $native !== \function_exists('symfony_rust_service_configurator')
) {
    throw new \LogicException('Unexpected service setup backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$properties = (new \ReflectionMethod($dumper, 'addServiceProperties'))->getClosure($dumper);
$methods = (new \ReflectionMethod($dumper, 'addServiceMethodCalls'))->getClosure($dumper);
$configure = (new \ReflectionMethod($dumper, 'addServiceConfigurator'))->getClosure($dumper);
$page = (new Definition('Page'))->setConfigurator(['Shop\Setup', 'apply']);
$configure($page);
if ($native) {
    $missing = new Reference('missing', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);
    if ("        \$a->scale = 2;\n" !== serviceProperties($dumper, ['scale' => 2], 'a', 127)
        || "        \$a = \$a->copy(2);\n" !== serviceMethods($dumper, [['copy', [2], true]], 'a', 127)
        || "        \\Shop\\Setup::apply(\$a);\n" !== serviceConfigurator($dumper, $page->getConfigurator(), 'a', 127)
        || null !== serviceProperties($dumper, ['scale' => 2, 'late' => new Definition('Later')], 'a', 127)
        || null !== serviceMethods($dumper, [['begin', []], ['set', [[$missing]]]], 'a', 127)
        || null !== serviceConfigurator($dumper, ['%class%', 'finish'], 'a', 127)
    ) {
        throw new \LogicException('Unexpected native service setup.');
    }
}

for ($i = 0; $i < 512; ++$i) {
    $page->setProperties(['offset' => $i]);
    $page->setMethodCalls([])->addMethodCall('shift', [$i], 0 === $i % 2);
    $method = 0 === $i % 2 ? 'start' : 'finish';
    $page->setConfigurator(['Shop\Setup', $method]);
    $prefix = 0 === $i % 2 ? '$a = ' : '';
    if ("        \$a->offset = {$i};\n" !== $properties($page, 'a')
        || "        {$prefix}\$a->shift({$i});\n" !== $methods($page, 'a', null)
        || "        \\Shop\\Setup::{$method}(\$a);\n" !== $configure($page, 'a')
    ) {
        throw new \LogicException('Stale service setup.');
    }
}
