<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_instance_statement')) {
    throw new LogicException('Unexpected inline receiver backend.');
}

$builder = new ContainerBuilder();
$builder->setParameter('price', 17);
$builder->setParameter('label', 'Shop');
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
$locals = new SplObjectStorage();
(new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $locals);
$emit = Closure::bind(static fn ($definition, $prefix = '') => $dumper->addNewInstance($definition, $prefix), null, PhpDumper::class);
$method = new ReflectionMethod($dumper, 'addNewInstance');
$check = static function (Definition $factory, string $expected) use ($native, $dumper, $method, $emit) {
    $prefix = 'return ((';
    $expected = $prefix.$expected."));\n";
    for ($n = 0; $n < 3; ++$n) {
        if ($expected !== $emit($factory, $prefix)) {
            throw new LogicException('Unexpected receiver statement.');
        }
    }
    if ($native && $expected !== symfony_rust_instance_statement($dumper, $factory, $prefix, $method->getStaticVariables()['statementBound'])) {
        throw new LogicException('Missing native receiver for '.$expected);
    }
};

$shop = new Definition('App\Shop');
$factory = (new Definition('App\Page'))->setFactory([$shop, 'read']);
$check($factory, '(new \App\Shop())->read()');
if ('roots' === $phase) {
    $other = (new Definition())->setFactory([$factory, 'get']);
    for ($i = 0; $i < 4096; ++$i) {
        $shop->setArguments(['sku' => $i, 'label' => new Parameter('label'), 'origin' => new Reference('service_container')]);
        $factory->setArguments([new Parameter('price'), $i]);
        $code = "(new \\App\\Shop(sku: $i, label: 'Shop', origin: \$container))->read(17, $i)";
        $check($factory, $code);
        $check($other, "[$code, 'get']()");
    }
} elseif ('live' === $phase) {
    $shop->setFactory(['App\Store', 'open']);
    $check($factory, "[\\App\\Store::open(), 'read']()");
    $shop->setFactory('shop');
    $check($factory, "[\\shop(), 'read']()");
    $shop->setFactory(null)->addTag('container.tracked_for_reset', ['method' => 'clear']);
    $check($factory, "[\$container->trackForReset(new \\App\\Shop(), ['clear']), 'read']()");
    $shop->clearTag('container.tracked_for_reset');
    $locals[$shop] = new Variable('existing');
    $check($factory, '$existing->read()');
    $locals[$shop] = null;
    if ('NULL->read()' !== $emit($factory)) {
        throw new LogicException('A mapped null was mistaken for an absent receiver.');
    }
    unset($locals[$shop]);
    $check($factory, '(new \App\Shop())->read()');
    if ($native) {
        $circular = new Definition('App\Shop');
        $circular->setFactory([$circular, 'read']);
        foreach ([$circular, new class('App\Shop') extends Definition {}, (clone $shop)->addError('invalid'), (clone $shop)->setProperty('x', 17), (clone $shop)->setConfigurator('run'), (clone $shop)->addMethodCall('set'), new Definition('Uncached')] as $invalid) {
            if (null !== symfony_rust_instance_statement($dumper, $factory->setFactory([$invalid, 'read']), '', \PHP_INT_MAX)) {
                throw new LogicException('Unexpected native receiver.');
            }
        }
        $circular->setFactory(null);
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 256; ++$i) {
        $target = new Definition('App\Shop', [$i]);
        $weak = WeakReference::create($target);
        $factory->setFactory([$target, 'read']);
        $check($factory, "(new \\App\\Shop($i))->read()");
        $factory->setFactory(null);
        unset($target);
        if (null !== $weak->get()) {
            throw new LogicException('The previous receiver is still retained.');
        }
    }
} else {
    throw new LogicException('Unknown phase.');
}
