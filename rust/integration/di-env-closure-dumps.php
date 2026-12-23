<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function strtolower as lowerName;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== \extension_loaded('symfony_rust') || $native && !\function_exists('symfony_rust_env_closure_dump')) {
    throw new \LogicException('Unexpected environment closure dump support.');
}

$render = \Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$state = \Closure::bind(static fn ($dumper) => $dumper->exportedVariables, null, PhpDumper::class);
$builder = new ContainerBuilder();
$value = $builder->getParameterBag()->resolveValue('%env(SYMFONY_RUST_TEST_VALUE)%');
$warm = new EnvClosureArgument($value, 'empty', true);
$builder->register('controller', \stdClass::class)->setPublic(true)->setProperty('load', $warm);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$before = [$state($dumper), $builder->getEnvCounters()];
if ($native && (!\is_int(symfony_rust_env_closure_dump($dumper, $warm, 0))
    || $before !== [$state($dumper), $builder->getEnvCounters()])
) {
    throw new \LogicException('Binding a call site changed the cache or placeholder counters.');
}
$first = $render($dumper, $warm);
if ($native && $first !== symfony_rust_env_closure_dump($dumper, $warm, \PHP_INT_MAX)) {
    throw new \LogicException('Expected native rendering on a cache hit.');
}

if ('roots' === $phase) {
    $arg = new EnvClosureArgument($value.$value, 0);
    $snapshot = $state($dumper);
    $expected = $builder->getEnvCounters();
    ++$expected['SYMFONY_RUST_TEST_VALUE'];
    $cold = $native ? symfony_rust_env_closure_dump($dumper, $arg, \PHP_INT_MAX) : $render($dumper, $arg);
    if (!\is_string($cold) || 2 !== substr_count($cold, '->getEnv(') || !str_ends_with($cold, ', 0)->__invoke(...)')
        || isset($snapshot[$value.$value]) || !isset($state($dumper)[$value.$value])
    ) {
        throw new \LogicException('A fresh export must publish just the completed expression.');
    }
    for ($i = 0; $i < 4096; ++$i) {
        if ($cold !== $render($dumper, $arg) || $expected !== $builder->getEnvCounters()) {
            throw new \LogicException('A cached export counted the placeholder twice.');
        }
    }
} elseif ('live' === $phase) {
    $custom = new class($value) extends EnvClosureArgument {
        public function getValue(): string
        {
            return 'custom';
        }
    };
    $unknown = 'env_0123456789abcdef_UNKNOWN_0123456789abcdef0123456789abcdef';
    $before = [$state($dumper), $builder->getEnvCounters()];
    foreach ([$custom, new EnvClosureArgument('new'.$value, $unknown), new EnvClosureArgument($unknown), new EnvClosureArgument($value, [])] as $arg) {
        if ($native && (null !== symfony_rust_env_closure_dump($dumper, $arg, \PHP_INT_MAX)
            || $before !== [$state($dumper), $builder->getEnvCounters()])) {
            throw new \LogicException('A declined export left partial state.');
        }
    }
    if ("fn () => 'custom'" !== $render($dumper, $custom)) {
        throw new \LogicException('The overridden getter was skipped.');
    }

    // The replacement callback is recreated even after the first export.
    $GLOBALS['lowerCalls'] = 0;
    function strtolower(string $name): string
    {
        ++$GLOBALS['lowerCalls'];

        return lowerName($name);
    }
    $arg = new EnvClosureArgument('prefix'.$value.'suffix');
    if ($native && null !== symfony_rust_env_closure_dump($dumper, $arg, \PHP_INT_MAX)) {
        throw new \LogicException('A late namespace override must run in PHP.');
    }
    $render($dumper, $arg);
    if (!$GLOBALS['lowerCalls']) {
        throw new \LogicException('The replacement callback missed the late override.');
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $arg = new EnvClosureArgument('key'.$i.$value, false);
        $weak = \WeakReference::create($arg);
        $code = $native ? symfony_rust_env_closure_dump($dumper, $arg, \PHP_INT_MAX) : $render($dumper, $arg);
        unset($arg);
        if ($weak->get() || !\is_string($code) || !str_contains($code, "'key".$i."'")) {
            throw new \LogicException('Unexpected source or retained environment argument.');
        }
    }
} else {
    throw new \LogicException('Unknown environment closure phase.');
}

echo 'Environment closure dump checks passed ('.$phase.").\n";
