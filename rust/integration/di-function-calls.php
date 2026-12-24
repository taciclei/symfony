<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\FunctionCalls;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_function_configurator as functionConfigurator;
use function symfony_rust_instance_statement as instanceStatement;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function make_item(int $id): \stdClass
{
    return (object) ['id' => $id];
}

function prepare_item(\stdClass $item): void
{
    $item->ready = true;
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_statement')
    || $native !== \function_exists('symfony_rust_function_configurator')
) {
    throw new \LogicException('Unexpected function backend.');
}
if ($native && ("        prepare(\$item);\n" !== functionConfigurator('prepare', 'item')
    || null !== functionConfigurator([], 'item')
    || null !== functionConfigurator('prepare', null)
    || null !== functionConfigurator('0', 'item')
    || null !== functionConfigurator(str_repeat('p', 65537), 'item'))
) {
    throw new \LogicException('Unexpected function configurator.');
}

$builder = new ContainerBuilder();
for ($i = 0; $i < 6; ++$i) {
    $builder->register('item.'.$i, \stdClass::class)
        ->setFactory(__NAMESPACE__.'\make_item')
        ->setArguments([$i])
        ->setConfigurator(__NAMESPACE__.'\prepare_item')
        ->setPublic(true);
}
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'FunctionCallContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options)) {
    throw new \LogicException('Unexpected function dump.');
}
eval(substr($code, 5));
$container = new \FunctionCallContainer();
for ($i = 0; $i < 6; ++$i) {
    $item = $container->get('item.'.$i);
    if ($i !== $item->id || !$item->ready || $item !== $container->get('item.'.$i)) {
        throw new \LogicException('Unexpected function service.');
    }
}

$create = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$page = new Definition('Shop\Page');
$factory = (new Definition('Shop\Page'))->setFactory('Shop\load');
$prefix = 'return ';
if ($native && null !== instanceStatement($dumper, $factory, $prefix, 0)) {
    throw new \LogicException('Unexpected function before export.');
}
for ($i = 0; $i < 4; ++$i) {
    if ("return new \\Shop\\Page();\n" !== $create($page, $prefix)
        || "return \\Shop\\load();\n" !== $create($factory, $prefix)
    ) {
        throw new \LogicException('Unexpected function statement.');
    }
}

if ($native) {
    $bound = instanceStatement($dumper, $page, $prefix, 0);
    if (!\is_int($bound) || !$bound) {
        throw new \LogicException('Unexpected constructor binding.');
    }
    $call = instanceStatement($dumper, $factory, $prefix, $bound);
    if (!\is_int($call) || !$call || "return \\Shop\\load();\n" !== instanceStatement($dumper, $factory, $prefix, $bound | $call)) {
        throw new \LogicException('Unexpected function binding.');
    }
    $bound |= $call;
    $factory->setArguments([12]);
    $join = instanceStatement($dumper, $factory, $prefix, $bound);
    if (!\is_int($join) || !$join || "return \\Shop\\load(12);\n" !== instanceStatement($dumper, $factory, $prefix, $bound | $join)) {
        throw new \LogicException('Unexpected function arguments.');
    }
    foreach (['current', '@=value', '', '0', 'invalid-name', '%factory%'] as $name) {
        if (null !== instanceStatement($dumper, $factory->setFactory($name), $prefix, $bound | $join)) {
            throw new \LogicException('Unexpected special factory.');
        }
    }
}
