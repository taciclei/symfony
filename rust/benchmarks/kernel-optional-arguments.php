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
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\SessionValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Request::class, ArgumentMetadata::class, DefaultValueResolver::class, SessionValueResolver::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$default = new DefaultValueResolver();
$session = new SessionValueResolver();
$object = new stdClass();
$plain = new Request();
$ready = new Request();
$shadowed = new Request(attributes: ['item' => null]);
$ready->setSession($service = new Session(new MockArraySessionStorage()));
$shadowed->setSession($service);
$cases = [
    'scalar' => [$default, $plain, new ArgumentMetadata('item', 'int', false, true, 12), [12]],
    'null' => [$default, $plain, new ArgumentMetadata('item', 'int', false, true, null), [null]],
    'array' => [$default, $plain, new ArgumentMetadata('item', 'array', false, true, ['a' => 7]), [['a' => 7]]],
    'object' => [$default, $plain, new ArgumentMetadata('item', 'object', false, true, $object), [$object]],
    'none' => [$default, $plain, new ArgumentMetadata('item', 'int', false, false, null), []],
    'untyped' => [$default, $plain, new ArgumentMetadata('item', null, false, false, null), []],
    'nullable' => [$default, $plain, new ArgumentMetadata('item', 'int', false, false, null, true), [null]],
    'variadic' => [$default, $plain, new ArgumentMetadata('item', 'int', true, false, null, true), []],
    'no session' => [$session, $plain, new ArgumentMetadata('item', SessionInterface::class, false, false, null), []],
    'ready' => [$session, $ready, new ArgumentMetadata('item', SessionInterface::class, false, false, null), [$service]],
    'shadowed' => [$session, $shadowed, new ArgumentMetadata('item', SessionInterface::class, false, false, null), []],
    'other class' => [$session, $ready, new ArgumentMetadata('item', stdClass::class, false, false, null), []],
    'concrete' => [$session, $ready, new ArgumentMetadata('item', Session::class, false, false, null), [$service]],
    'concrete shadow' => [$session, $shadowed, new ArgumentMetadata('item', Session::class, false, false, null), []],
];
$results = [];
foreach ($cases as $name => [$resolver, $request, $argument, $expected]) {
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $resolver->resolve($request, $argument);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $result) {
        throw new RuntimeException('Unexpected result for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
