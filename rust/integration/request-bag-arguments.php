<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$function = new ReflectionFunction('symfony_rust_request_bags');
$names = ['receiver', 'body', 'query', 'attributes', 'cookies', 'files', 'server'];
if (7 !== $function->getNumberOfRequiredParameters() || 7 !== $function->getNumberOfParameters() || 'bool' !== (string) $function->getReturnType()) {
    throw new LogicException('The bag helper signature changed.');
}
foreach ($function->getParameters() as $i => $parameter) {
    if ($names[$i] !== $parameter->getName() || 'mixed' !== (string) $parameter->getType()
        || $parameter->isPassedByReference() || !$parameter->getAttributes(SensitiveParameter::class)) {
        throw new LogicException('Unexpected bag parameter.');
    }
}

foreach ([0, 6, 8] as $count) {
    try {
        $function->invokeArgs(array_fill(0, $count, null));
        throw new LogicException('The bag helper accepted the wrong number of arguments.');
    } catch (ArgumentCountError $e) {
        if (sprintf('symfony_rust_request_bags() expects exactly 7 arguments, %d given', $count) !== $e->getMessage()) {
            throw $e;
        }
    }
}

$reflection = new ReflectionClass(Request::class);
foreach (array_slice($names, 1) as $name) {
    $request = $reflection->newInstanceWithoutConstructor();
    $before = (array) $request;
    $args = array_fill_keys($names, []);
    $args['receiver'] = $request;
    $args[$name] = null;
    if ($function->invokeArgs(array_reverse($args)) || $before !== (array) $request) {
        throw new LogicException('The bag helper wrote before validating all inputs.');
    }
}

try {
    new Request(files: ['invalid' => false]);
    throw new LogicException('Missing file validation failure.');
} catch (InvalidArgumentException $e) {
    foreach ($e->getTrace() as $frame) {
        if ($function->getName() === $frame['function']
            && array_fill(0, 7, SensitiveParameterValue::class) === array_map('get_debug_type', $frame['args'] ?? [])) {
            return;
        }
    }

    throw new LogicException('The native frame must redact all seven arguments.');
}
