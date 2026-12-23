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
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_parameter_metadata')) {
    throw new LogicException('Unexpected parameter metadata backend.');
}

$render = Closure::bind(static fn ($d) => [$d->addDeprecatedParameters(), $d->addNonEmptyParameters()], null, PhpDumper::class);
$slot = new ReflectionProperty(Container::class, 'parameterBag');
$builder = new ContainerBuilder();
$builder->compile();
$original = $builder->getParameterBag();
$template = new PhpDumper($builder);
$deprecated = ['z' => ['vendor/app', '1.0', 'Replace %s', 'z'], 'a' => ['app', '1.1', 'Upgrade %s', 'a']];
$required = ['z' => 'Second', 'a' => 'First'];
$slot->setValue($builder, new FrozenParameterBag([], $deprecated, $required));
$expected = $render($template);
if (!str_contains($expected[0], "'a' => ['app', '1.1', 'Upgrade %s', 'a'],") || !str_contains($expected[1], "'a' => 'First',")) {
    throw new LogicException('Missing parameter metadata.');
}
if ($native) {
    foreach ([$deprecated, $required] as $i => $values) {
        $rows = symfony_rust_parameter_metadata($values, 0 === $i, 1);
        ksort($values);
        $tail = symfony_rust_parameter_metadata($values, 0 === $i, 0);
        if (!is_string($rows) || !is_string($tail) || !str_contains($expected[$i], $rows)
            || $tail !== substr($rows, strpos($rows, "\n") + 1)
            || 1 !== (new ReflectionMethod(PhpDumper::class, $i ? 'addNonEmptyParameters' : 'addDeprecatedParameters'))->getStaticVariables()['bound']
        ) {
            throw new LogicException('Unexpected sorted rows or first binding.');
        }
    }
    if (2 !== symfony_rust_parameter_metadata(['key' => "a\nb"], false, 1)
        || null !== symfony_rust_parameter_metadata(['02' => 'two'], false, 1)
        || null !== symfony_rust_parameter_metadata(['key' => str_repeat('a', 4097)], false, 1)
        || null !== symfony_rust_parameter_metadata(['key' => array_fill(0, 17, 'x')], true, 1)
        || null !== symfony_rust_parameter_metadata(['key' => 'value'], false, -1)
    ) {
        throw new LogicException('Unexpected binding or fallback.');
    }
}

if ('roots' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $required['z'] = "Line\n".$i;
        $deprecated['a'][2] = "New\n".$i;
        $slot->setValue($builder, new FrozenParameterBag([], $deprecated, $required));
        $output = $render($template);
        foreach ([$deprecated, $required] as $j => $values) {
            if (!str_contains($output[$j], ".\"\\n\".'".$i."'")
                || $native && !str_contains($output[$j], symfony_rust_parameter_metadata($values, !$j, 2))
            ) {
                throw new LogicException('The multiline message changed.');
            }
        }
    }
} elseif ('live' === $phase) {
    $label = 'before';
    $required['z'] = &$label;
    $deprecated['a'][2] = &$label;
    $slot->setValue($builder, new FrozenParameterBag([], $deprecated, $required));
    for ($i = 0; $i < 1024; ++$i) {
        $label = 'live '.$i;
        [$old, $message] = $render($template);
        if (!str_contains($old, "'".$label."'") || !str_contains($message, "'".$label."'")
            || $native && (null !== symfony_rust_parameter_metadata($deprecated, true, 1)
                || null !== symfony_rust_parameter_metadata($required, false, 1))
        ) {
            throw new LogicException('A referenced message was frozen.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $object = new stdClass();
        $slot->setValue($builder, $bag = new FrozenParameterBag([], ['z' => [$object]], ['a' => $object]));
        $dumper = clone $template;
        $refs = [WeakReference::create($object), WeakReference::create($bag), WeakReference::create($dumper)];
        if ($native && null !== symfony_rust_parameter_metadata($bag->allNonEmpty(), false, 1)) {
            throw new LogicException('Exported an application object.');
        }
        $render($dumper);
        $slot->setValue($builder, $original);
        unset($object, $bag, $dumper);
        foreach ($refs as $ref) {
            if ($ref->get()) {
                throw new LogicException('A temporary object survived the dump.');
            }
        }
    }
} else {
    throw new LogicException('Unknown parameter metadata phase.');
}

echo 'Parameter metadata checks passed ('.$phase.").\n";
