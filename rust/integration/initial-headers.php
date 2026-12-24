<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\HeaderBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

if ($native) {
    $function = new ReflectionFunction('symfony_rust_header_initial');
    foreach (['bag' => 'mixed', 'headers' => 'array'] as $name => $type) {
        $argument = new ReflectionParameter($function->getName(), $name);
        if ($type !== (string) $argument->getType() || $argument->isOptional()
            || !$argument->getAttributes(SensitiveParameter::class)) {
            throw new LogicException('Unexpected signature for '.$name);
        }
    }
    $call = $function->getClosure();
    foreach ([null, false, 1, 'secret', new stdClass()] as $invalid) {
        foreach ([true, false] as $direct) {
            try {
                $direct ? symfony_rust_header_initial(null, $invalid) : $call(headers: $invalid, bag: null);
                throw new LogicException('Invalid headers were accepted.');
            } catch (TypeError $exception) {
                if ('Invalid value given for argument `headers`.' !== $exception->getMessage()) {
                    throw $exception;
                }
            }
        }
    }
}

$bag = new HeaderBag();
for ($i = 0; $i < 4096; ++$i) {
    $value = "value\0".$i;
    $fields = ['Foo_Bar' => &$value];
    $expected = ['foo-bar' => [$value]];
    if ($i & 1) {
        $fields['Foo-Bar'] = ['second', null];
        $expected['foo-bar'] = ['second', null];
    }
    if ($i & 2) {
        $fields["X_\xff"] = 'binary';
        $expected["x-\xff"] = ['binary'];
    }
    $actual = new HeaderBag($fields);
    if ($native && ($expected !== symfony_rust_header_initial($bag, $fields)
        || $expected !== $call(headers: $fields, bag: $bag))) {
        throw new LogicException('Inconsistent initial header map at iteration '.$i);
    }
    $value = 'changed';
    if ($expected !== $actual->all() || [] !== $bag->all()) {
        throw new LogicException('A header retained the source reference.');
    }
}

echo "Initial headers passed 4096 iterations.\n";
