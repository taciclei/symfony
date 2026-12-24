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
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\Reference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

enum DefaultMode
{
    case Retail;
}

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_parameter_defaults')) {
    throw new LogicException('Unexpected parameter defaults backend.');
}

$render = Closure::bind(static fn ($d) => $d->addDefaultParametersMethod(), null, PhpDumper::class);
$state = Closure::bind(static fn ($d) => [$d->dynamicParameters, $d->exportedVariables], null, PhpDumper::class);
$slot = new ReflectionProperty(Container::class, 'parameterBag');
$builder = new ContainerBuilder();
$builder->setParameter('area', '%env(SYMFONY_RUST_DEFAULT_AREA)%');
$builder->compile();
$template = new PhpDumper($builder);
$template->dump(['debug' => false]);
$marker = $builder->getParameter('area');
$original = $builder->getParameterBag();
$slot->setValue($builder, $bag = new FrozenParameterBag([
    'sku' => 17,
    'area' => [$marker, $marker],
    'currency' => 'EUR',
    'mode' => DefaultMode::Retail,
]));
$counts = $builder->getEnvCounters();
$expected = $counts;
++$expected['SYMFONY_RUST_DEFAULT_AREA'];
$dumper = clone $template;
if ($native) {
    if (null !== symfony_rust_parameter_defaults($dumper, $original, \PHP_INT_MAX)
        || !is_int(symfony_rust_parameter_defaults($dumper, $bag, 0))
        || [[], []] !== $state($dumper) || $counts !== $builder->getEnvCounters()
    ) {
        throw new LogicException('Attempted to commit a stale or unbound batch.');
    }
    $rows = symfony_rust_parameter_defaults($dumper, $bag, \PHP_INT_MAX);
    if (!is_array($rows) || ['area', 'mode'] !== array_keys($rows[1])
        || !str_contains($rows[0], "'sku' => 17,") || !str_contains($rows[0], "'currency' => 'EUR',")
        || 2 !== substr_count($rows[1]['area'], '$container->getEnv(')
        || $expected !== $builder->getEnvCounters()
    ) {
        throw new LogicException('Missing native defaults or incorrect environment counts.');
    }
}
$code = $render($dumper);
if ($expected !== $builder->getEnvCounters() || ['area' => true, 'mode' => true] !== $state($dumper)[0]
    || $native && (!str_contains($code, $rows[0]) || !str_contains($code, implode("\n", $rows[1])))
) {
    throw new LogicException('Generated methods disagree with the default rows.');
}

if ($native) {
    $slot->setValue($builder, $tail = new FrozenParameterBag(['first' => 1, 'mode' => DefaultMode::Retail, 'last' => 7]));
    $next = clone $template;
    $data = symfony_rust_parameter_defaults($next, $tail, false);
    if (!is_array($data) || "            'last' => 7," !== $data[0] || ['mode'] !== array_keys($data[1])
        || !is_int($data[2]) || ['mode', 'last'] !== array_keys($state($next)[1])
    ) {
        throw new LogicException('The first row was repeated or the remaining defaults were lost.');
    }
    $slot->setValue($builder, $tail = new FrozenParameterBag(['first' => DefaultMode::Retail, 'last' => 7]));
    if (!is_int(symfony_rust_parameter_defaults($next, $tail, true))) {
        throw new LogicException('The enum row cannot bind the skipped preg_match call.');
    }
}

if ($native && !function_exists('symfony_rust_parameter_block')) {
    throw new LogicException('Missing native parameter method filter.');
}
if ('roots' === $phase) {
    $layout = new ReflectionProperty(PhpDumper::class, 'asFiles');
    foreach ([false, true] as $files) {
        foreach ([[], ['sku' => ['vendor/package', '1.0', 'Deprecated']]] as $deprecated) {
            foreach ([[], ['sku' => 'Missing']] as $required) {
                $slot->setValue($builder, new FrozenParameterBag(['sku' => 7], $deprecated, $required));
                $probe = clone $template;
                $layout->setValue($probe, $files);
                $methods = $render($probe);
                if ($files !== str_contains($methods, '$this->buildParameters')
                    || (bool) $deprecated !== str_contains($methods, 'self::DEPRECATED_PARAMETERS')
                    || (bool) $required !== str_contains($methods, 'self::NONEMPTY_PARAMETERS')
                ) {
                    throw new LogicException('The generated methods have the wrong guards.');
                }
            }
        }
    }
    if ($native) {
        $raw = "before\nif buildParameters\n    body\n}\n\nafter\n";
        if ("before\nafter\n" !== symfony_rust_parameter_block($raw, 1, 0)
            || null !== symfony_rust_parameter_block($raw, 3, 0)
            || null !== symfony_rust_parameter_block(str_repeat('x', 8193), 1, 0)
        ) {
            throw new LogicException('Unexpected parameter block removal.');
        }
        $originalLimit = ini_set('pcre.backtrack_limit', '999999');
        try {
            if (null !== symfony_rust_parameter_block($raw, 1, 1)) {
                throw new LogicException('Ignored the configured PCRE limit.');
            }
        } finally {
            ini_set('pcre.backtrack_limit', $originalLimit);
        }
    }
    for ($i = 0; $i < 1024; ++$i) {
        $items = ['item.'.$i => [$i, 'key' => ['a' => 0, -1 => null]]];
        if ($i % 2) {
            $items['mode'] = [DefaultMode::Retail];
        }
        $slot->setValue($builder, $bag = new FrozenParameterBag($items));
        $dumper = clone $template;
        $code = $render($dumper);
        if (($i % 2 ? ['mode' => true] : []) !== $state($dumper)[0]) {
            throw new LogicException('Stale dynamic parameter.');
        }
        if ($native) {
            $rows = symfony_rust_parameter_defaults($other = clone $template, $bag, \PHP_INT_MAX);
            if (!is_array($rows) || !str_contains($code, $rows[0])
                || !str_contains($code, implode("\n", $rows[1])) || $state($other)[1] !== $state($dumper)[1]
            ) {
                throw new LogicException('Parameter batch or cache differs.');
            }
        }
    }
} elseif ('live' === $phase) {
    $slot->setValue($builder, $bag = new FrozenParameterBag(['area' => $marker, 'mode' => DefaultMode::Retail, 'bad' => [new Reference('service')]]));
    $dumper = clone $template;
    if ($native && (null !== symfony_rust_parameter_defaults($dumper, $bag, \PHP_INT_MAX)
        || [[], []] !== $state($dumper) || $expected !== $builder->getEnvCounters())
    ) {
        throw new LogicException('A rejected batch modified the dumper or builder.');
    }
    try {
        $render($dumper);
        throw new LogicException('Unexpected service reference.');
    } catch (InvalidArgumentException $e) {
        ++$expected['SYMFONY_RUST_DEFAULT_AREA'];
        if (!str_contains($e->getMessage(), '/0/0') || $expected !== $builder->getEnvCounters()
            || ['area' => true, 'mode' => true] !== $state($dumper)[0]
        ) {
            throw new LogicException('PHP lost side effects before a service reference.');
        }
    }
    $value = 'first';
    $slot->setValue($builder, $bag = new FrozenParameterBag(['live' => &$value]));
    foreach (['first', 'second'] as $value) {
        if (!str_contains($render($dumper), "'live' => '".$value."'") || $native && null !== symfony_rust_parameter_defaults($dumper, $bag, \PHP_INT_MAX)) {
            throw new LogicException('A referenced value was frozen.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $object = new stdClass();
        $slot->setValue($builder, $bag = new FrozenParameterBag(['title' => 'Title '.$i, 'item' => $object]));
        $dumper = clone $template;
        $refs = [WeakReference::create($object), WeakReference::create($bag), WeakReference::create($dumper)];
        if ($native && null !== symfony_rust_parameter_defaults($dumper, $bag, \PHP_INT_MAX)) {
            throw new LogicException('Exported an application object.');
        }
        $render($dumper);
        $slot->setValue($builder, $original);
        unset($bag, $dumper, $object);
        foreach ($refs as $ref) {
            if ($ref->get()) {
                throw new LogicException('A temporary object survived the dump.');
            }
        }
    }
} else {
    throw new LogicException('Unknown default parameter phase.');
}

echo 'Parameter defaults checks passed ('.$phase.").\n";
