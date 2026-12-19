<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\HeaderUtils;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

if (extension_loaded('symfony_rust')) {
    $method = new ReflectionFunction('symfony_rust_header_utils_map');
    $parameter = $method->getParameters()[0];
    if ('parts' !== $parameter->name || 'array' !== (string) $parameter->getType() || 'mixed' !== (string) $method->getReturnType() || !$parameter->getAttributes(SensitiveParameter::class)) {
        throw new LogicException('The map signature changed.');
    }
    try {
        symfony_rust_header_utils_map('invalid');
        throw new LogicException('Invalid map arguments must fail.');
    } catch (TypeError $error) {
        if ('Invalid value given for argument `parts`.' !== $error->getMessage()) {
            throw $error;
        }
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $name = ['X', "Y\0\xff", '42', '042'][$i % 4];
    $value = [null, 'last', false, true][($i >> 2) % 4];
    $parts = [['First', 'before'], [$name, $value], ['FIRST']];
    $expected = ['first' => true, strtolower($name) => $value ?? true];
    if (extension_loaded('symfony_rust') && $expected !== symfony_rust_header_utils_map(parts: $parts)) {
        throw new RuntimeException('Unexpected direct map at '.$i);
    }
    if ($expected !== HeaderUtils::combine($parts)) {
        throw new RuntimeException('Unexpected public map at '.$i);
    }
    $parts[1][1] = $i;
    $expected[strtolower($name)] = $i;
    if ($expected !== HeaderUtils::combine($parts)) {
        throw new RuntimeException('Unexpected fallback at '.$i);
    }
}

// A late declaration changes eligibility for the direct helper.
if (extension_loaded('symfony_rust')) {
    eval('namespace Symfony\Component\HttpFoundation; function strtolower($name) { return "custom"; }');
    if (null !== symfony_rust_header_utils_map([['Name']])) {
        throw new LogicException('The namespace override was ignored.');
    }
}

echo "Header map checks passed 4096 iterations.\n";
