<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected parameter backend.');
}

$nullableKey = (new ReflectionFunction(static fn (?string $key = null) => $key))->getParameters()[0];
$optionalDefault = (new ReflectionFunction(static fn (string $key, mixed $default = null) => $default))->getParameters()[1];
$internal = $native && !ini_get('opcache.preload');
foreach ([ParameterBag::class, InputBag::class] as $class) {
    $bag = new $class([1 => 'one']);
    foreach (['get', 'has', 'all'] as $name) {
        $method = new ReflectionMethod($class, $name);
        $parameters = $method->getParameters();
        if ($method->isInternal() !== $internal || !$method->isPublic() || $method->isStatic()
            || ('get' === $name ? 2 : 1) !== count($parameters)
            || ('all' === $name ? 0 : 1) !== $method->getNumberOfRequiredParameters()
            || ('get' === $name && (string) $optionalDefault !== (string) $parameters[1])
            || ('all' === $name && (string) $nullableKey !== (string) $parameters[0])
            || 'key' !== $parameters[0]->getName()
            || ('all' === $name ? '?string' : 'string') !== (string) $parameters[0]->getType()) {
            throw new LogicException('Unexpected parameter method signature.');
        }
    }
    $key = 1;
    if ('one' !== (new ReflectionMethod($bag, 'get'))->invokeArgs($bag, ['key' => &$key]) || 1 !== $key) {
        throw new LogicException('Key conversion changed the caller reference.');
    }
}

for ($i = 0; $i < 2; ++$i) {
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/ParameterBagMethods.php';
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/InputBagMethods.php';
}

$parameters = new class extends ParameterBag {
    public int $revision = 0;
};
$input = new InputBag();
for ($i = 0; $i < 4096; ++$i) {
    $key = $i % 2 ? '01' : '1';
    $parameters->revision = $i;
    $data = [1 => $i, '01' => -$i, "a\0b" => null, 'row' => [$i]];
    $parameters->replace($data);
    $input->replace($data);
    foreach ([$parameters, $input] as $bag) {
        if (!$bag->has("a\0b") || null !== $bag->get("a\0b", 'default') || [] !== $bag->all("a\0b")
            || $data[$key] !== $bag->get($key) || $bag->has('missing') || $i !== $bag->get('missing', $i)
            || [$i] !== $bag->all('row') || $data !== $bag->all()) {
            throw new LogicException('A parameter read lost the current map or the key type.');
        }
    }
}
