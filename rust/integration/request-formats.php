<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Internal\RequestFormatMethods;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || !class_exists(Request::class)) {
    throw new LogicException('Unexpected request backend.');
}

$internal = $native && !ini_get('opcache.preload');
$request = new Request();
foreach (['getRequestFormat', 'getPreferredFormat'] as $name) {
    $method = new ReflectionMethod(Request::class, $name);
    if ($method->isInternal() !== $internal || !$method->isPublic() || $method->isStatic()
        || 1 !== $method->getNumberOfParameters() || 0 !== $method->getNumberOfRequiredParameters()
        || '?string' !== (string) $method->getParameters()[0]->getType()) {
        throw new LogicException('Unexpected format method signature.');
    }
    $default = 42;
    if ('42' !== $method->invokeArgs($request, ['default' => &$default]) || 42 !== $default) {
        throw new LogicException('The caller must retain the original value.');
    }
    $failure = new RuntimeException('Default conversion failed.');
    $argument = new class($failure) implements Stringable {
        public function __construct(private RuntimeException $failure)
        {
        }

        public function __toString(): string
        {
            throw $this->failure;
        }
    };
    try {
        $request->$name($argument);
        throw new LogicException('Missing conversion failure.');
    } catch (RuntimeException $exception) {
        if ($exception !== $failure) {
            throw $exception;
        }
    }
}

for ($i = 0; $i < 2; ++$i) {
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/RequestFormatMethods.php';
}
if ((new ReflectionClass(RequestFormatMethods::class))->isInternal() !== $internal) {
    throw new LogicException('Unexpected trait after repeated inclusion.');
}
for ($i = 0; $i < 4096; ++$i) {
    $value = $i % 2 ? '0' : "x\0y";
    $request = new Request(attributes: ['_format' => $value], server: ['HTTP_ACCEPT' => 'application/json']);
    $expected = $value ?: 'json';
    if ($expected !== $request->getPreferredFormat(null) || $value !== $request->getRequestFormat()) {
        throw new LogicException('Unexpected format after negotiation.');
    }
    $request->setRequestFormat('xml');
    if ('xml' !== $request->getRequestFormat() || $expected !== $request->getPreferredFormat()) {
        throw new LogicException('Unexpected cached format.');
    }
}
