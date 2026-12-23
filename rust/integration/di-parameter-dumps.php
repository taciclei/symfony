<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_parameter_dump')) {
    throw new LogicException('Unexpected parameter dump support.');
}

$render = Closure::bind(static fn ($d, $name) => $d->dumpParameter($name), null, PhpDumper::class);
$state = Closure::bind(static fn ($d) => $d->exportedVariables, null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->setParameter('items', ['sku' => 'one', 'also' => ['one', 'two']]);
$builder->setParameter('label', 'Store');
$builder->setParameter('nothing', null);
$builder->setParameter('region', '%env(SYMFONY_RUST_TEST_REGION)%');
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$bag = new ReflectionProperty(Container::class, 'parameterBag');
$before = $state($dumper);
if ($native && (!is_int(symfony_rust_parameter_dump($dumper, 'items', 0)) || $before !== $state($dumper))) {
    throw new LogicException('A binding attempt committed exports.');
}
$expected = "\$container->parameters['items']";
if ($expected !== $render($dumper, 'items') || ['sku', 'one', 'also', 'two'] !== array_keys($state($dumper))) {
    throw new LogicException('Unexpected parameter slot or export order.');
}

if ('roots' === $phase) {
    (new ReflectionMethod($dumper, 'addDefaultParametersMethod'))->invoke($dumper);
    $cases = ['label' => "'Store'", 'nothing' => 'NULL', 'region' => "\$container->getParameter('region')", 'items' => $expected, 'absent' => "\$container->getParameter('absent')"];
    for ($i = 0; $i < 512; ++$i) {
        foreach ($cases as $name => $source) {
            if ($source !== $render($dumper, $name) || $native && $source !== symfony_rust_parameter_dump($dumper, $name, \PHP_INT_MAX)) {
                throw new LogicException('Unexpected parameter expression for '.$name);
            }
        }
    }
} elseif ('live' === $phase) {
    foreach ([new stdClass(), "line\nbreak", "a\0b", str_repeat('x', 4097)] as $leaf) {
        $bag->setValue($builder, new FrozenParameterBag(['items' => ['first', ['last' => $leaf]]]));
        $before = $state($dumper);
        if ($native && (null !== symfony_rust_parameter_dump($dumper, 'items', \PHP_INT_MAX) || $before !== $state($dumper))) {
            throw new LogicException('A declined leaf leaked its export delta.');
        }
    }
    $bag->setValue($builder, new FrozenParameterBag(['numeric' => \NAN]));
    $warnings = [];
    set_error_handler(static function ($type, $message) use (&$warnings) {
        $warnings[] = [$type, $message];

        return true;
    });
    try {
        if ('NAN' !== $render($dumper, 'numeric') || $native && null !== symfony_rust_parameter_dump($dumper, 'numeric', \PHP_INT_MAX)) {
            throw new LogicException('Unexpected NaN handling.');
        }
    } finally {
        restore_error_handler();
    }
    if ([[\E_WARNING, 'unexpected NAN value was coerced to bool']] !== $warnings) {
        throw new LogicException('NaN conversion warnings changed.');
    }
    $bag->setValue($builder, new FrozenParameterBag(['old' => 42], ['old' => ['app/test', '1.0', 'Deprecated %s', 'old']]));
    $calls = 0;
    set_error_handler(static function ($type, $message) use (&$calls) {
        if (\E_USER_DEPRECATED === $type && str_contains($message, 'Deprecated old')) {
            ++$calls;

            return true;
        }

        return false;
    });
    try {
        for ($i = 0; $i < 64; ++$i) {
            if ('42' !== $render($dumper, 'old') || $native && null !== symfony_rust_parameter_dump($dumper, 'old', \PHP_INT_MAX)) {
                throw new LogicException('Skipped a deprecated parameter.');
            }
        }
    } finally {
        restore_error_handler();
    }
    if (64 !== $calls) {
        throw new LogicException('Each deprecated get() must run.');
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $old = WeakReference::create($builder->getParameterBag());
        $bag->setValue($builder, new FrozenParameterBag(['item' => $i]));
        $actual = $native ? symfony_rust_parameter_dump($dumper, 'item', \PHP_INT_MAX) : $render($dumper, 'item');
        if ($old->get() || (string) $i !== $actual) {
            throw new LogicException('Retained a previous parameter bag.');
        }
    }
} else {
    throw new LogicException('Unknown parameter dump phase.');
}

echo 'Parameter dump checks passed ('.$phase.").\n";
