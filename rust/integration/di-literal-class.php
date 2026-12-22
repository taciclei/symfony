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
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

use function substr as extractName;
use function symfony_rust_literal_builtins as literalBuiltins;
use function symfony_rust_literal_class as literalClass;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_literal_class') || $native !== \function_exists('symfony_rust_literal_builtins')) {
    throw new \LogicException('Unexpected class literal backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$literal = (new \ReflectionMethod($dumper, 'dumpLiteralClass'))->getClosure($dumper);
if ('ordinary' === $phase) {
    if ($native) {
        if (!literalBuiltins()) {
            throw new \LogicException('Expected the standard class name functions.');
        }
        foreach (['X', 'App\\Page', '_A1', "\x7f\\\xff2", str_repeat('A', 4094)] as $name) {
            if ('\\'.$name !== literalClass(var_export($name, true))) {
                throw new \LogicException('Unexpected native class name.');
            }
        }
        foreach ([null, [], false, new \stdClass(), 'bare', "'1A'", "'A\\\\2B'", "'A\\B'", "'A\0'", "'A'\n", '$service', "'".str_repeat('a', 4095)."'"] as $source) {
            if (null !== literalClass($source)) {
                throw new \LogicException('Expected the PHP class exporter.');
            }
        }
        ini_set('pcre.recursion_limit', '24');
        try {
            if (null !== literalClass("'Page'")) {
                throw new \LogicException('Ignored a custom recursion limit.');
            }
        } finally {
            ini_restore('pcre.recursion_limit');
        }
        preg_match('//u', "\xff");
        if (null !== literalClass("'Page'") || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
            throw new \LogicException('Lost a previous expression error.');
        }
    }
    foreach (['App\\Page', '\\App\\Page'] as $name) {
        if ('\\App\\Page' !== $literal(var_export($name, true)) || \PREG_NO_ERROR !== preg_last_error()) {
            throw new \LogicException('Unexpected namespace prefix.');
        }
    }

    return;
}

$source = match ($phase) {
    'early' => null,
    'dynamic' => '$name',
    'bare' => 'unquoted',
    'invalid' => "'1Class'",
    'late' => "'Store'",
};
if (null !== $source) {
    try {
        $literal($source);
    } catch (RuntimeException $e) {
        if (!\in_array($phase, ['invalid', 'bare'], true)) {
            throw $e;
        }
    }
}

if ($phase) {
    function substr(string $value, int $offset, ?int $length = null): string
    {
        return 'Custom\\'.extractName($value, $offset, $length);
    }
}

if ($native && literalBuiltins()) {
    throw new \LogicException('Missed the custom substring function.');
}
foreach (['Page', 'Item'] as $name) {
    if (('late' === $phase ? '\\' : '\\Custom\\').$name !== $literal(var_export($name, true))) {
        throw new \LogicException('Unexpected class binding for '.$phase);
    }
}
