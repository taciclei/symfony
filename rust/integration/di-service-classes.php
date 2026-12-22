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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_service_class as serviceClass;
use function var_export as exportValue;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_class')) {
    throw new \LogicException('Unexpected service class backend.');
}

function installExporter(): void
{
    function var_export(mixed $value, bool $return = false)
    {
        if (\is_string($value) && str_starts_with($value, 'Shop\\')) {
            $GLOBALS['seen'][] = $value;
        }

        return exportValue($value, $return);
    }
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$definition = (new Definition('Shop\Cart'))->setPublic(true);
(new \ReflectionProperty($builder, 'definitions'))->setValue($builder, ['shop' => $definition]);
$emit = (fn () => $this->addServiceInstance('shop', $definition, true))->bindTo($dumper, $dumper);
$phase = $argv[2] ?? 'plain';
$GLOBALS['seen'] = [];
if ('early' === $phase) {
    installExporter();
}

if ($native) {
    $first = serviceClass($dumper, $definition, 0);
    if ('early' === $phase ? null !== $first : !\is_int($first)) {
        throw new \LogicException('Unexpected initial class decision.');
    }
}

foreach (['Shop\Cart', 'Shop\Page', 'Shop\Page', 'Shop\Cart'] as $i => $name) {
    if (1 === $i && 'late' === $phase) {
        installExporter();
    }
    $definition->setClass($name);
    if ($native && 'early' !== $phase && 1 === $i && exportValue($name, true) !== serviceClass($dumper, $definition, $first)) {
        throw new \LogicException('Unexpected new class export.');
    }
    if ("        return \$container->services['shop'] = new \\$name();\n" !== $emit()) {
        throw new \LogicException('Unexpected class expression.');
    }
    if ($native && 'early' !== $phase && true !== serviceClass($dumper, $definition, $first)) {
        throw new \LogicException('Missing cached class.');
    }
}
if (('early' === $phase ? ['Shop\Cart', 'Shop\Page'] : []) !== $GLOBALS['seen']) {
    throw new \LogicException('Unexpected class exporter calls.');
}

if ($native && 'plain' === $phase) {
    $state = (new \ReflectionMethod($dumper, 'addServiceInstance'))->getStaticVariables();
    $long = new Definition('Shop\\'.str_repeat('Page', 12));
    $more = serviceClass($dumper, $long, $first);
    if ($state['classBound'] !== $first || !\is_int($more)
        || exportValue($long->getClass(), true) !== serviceClass($dumper, $long, $first | $more)
        || null !== serviceClass($dumper, new Definition('Shop\Bad-Name'), $first)
        || null !== serviceClass($dumper, new Definition('%cart.class%'), $first)
        || null !== serviceClass($dumper, new Definition('eNv_'.str_repeat('x', 40)), $first | $more)
        || null !== serviceClass($dumper, (clone $definition)->setLazy(true), $first)
        || null !== serviceClass($dumper, new class('Page') extends Definition {}, $first)
        || null !== serviceClass(new \stdClass(), $definition, $first)
        || null !== serviceClass($dumper, $definition, false)
    ) {
        throw new \LogicException('Unexpected service class delegation.');
    }

    $property = new \ReflectionProperty(ContainerBuilder::class, 'parameterBag');
    $bag = $property->getValue($builder);
    (function () { unset($this->parameterBag); })->call($builder);
    if (null !== serviceClass($dumper, $definition, $first)) {
        throw new \LogicException('Expected a live parameter bag.');
    }
    $property->setValue($builder, $bag);
    if (true !== serviceClass($dumper, $definition, $first)) {
        throw new \LogicException('Expected a restored parameter bag.');
    }
}
