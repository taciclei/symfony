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
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestAttributeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\VariadicValueResolver;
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

foreach ([Request::class, ArgumentMetadata::class, ArgumentResolver::class, RequestAttributeValueResolver::class, RequestValueResolver::class, VariadicValueResolver::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$attribute = new RequestAttributeValueResolver();
$requestValue = new RequestValueResolver();
$variadic = new VariadicValueResolver();
$object = new stdClass();
$cases = [
    'missing' => [$attribute, 'int', false, [], []],
    'skip variadic' => [$attribute, 'string', true, ['id' => 'x'], []],
    'int' => [$attribute, 'int', false, ['id' => 5], [5]],
    'padded' => [$attribute, 'int', false, ['id' => '06'], [6]],
    'negative' => [$attribute, 'int', false, ['id' => '-7'], [-7]],
    'string' => [$attribute, 'string', false, ['id' => '/page'], ['/page']],
    'float' => [$attribute, 'float', false, ['id' => 3.5], [3.5]],
    'float text' => [$attribute, 'float', false, ['id' => '30.25'], [30.25]],
    'union' => [$attribute, 'int|float', false, ['id' => '1'], ['1']],
    'untyped' => [$attribute, null, false, ['id' => 'x'], ['x']],
    'nullable' => [$attribute, 'int', false, ['id' => null], [null]],
    'bool' => [$attribute, 'bool', false, ['id' => 'on'], [true]],
    'stringify' => [$attribute, 'string', false, ['id' => 4], ['4']],
    'object' => [$attribute, stdClass::class, false, ['id' => $object], [$object]],
    'variadic' => [$variadic, 'string', true, ['id' => ['a', 'b']], ['a', 'b']],
    'keys' => [$variadic, 'string', true, ['id' => [4 => 'a', 'k' => 'b']], [4 => 'a', 'k' => 'b']],
    'empty' => [$variadic, 'string', true, [], []],
    'request' => [$requestValue, Request::class, false, [], null],
    'shadowed' => [$requestValue, Request::class, false, ['id' => null], []],
    'other class' => [$requestValue, stdClass::class, false, [], []],
];

foreach ($cases as $name => [$reader, $type, $spread, $values, $expected]) {
    $request = new Request(attributes: $values);
    $expected ??= [$request];
    $metadata = new ArgumentMetadata('id', $type, $spread, false, null, 'nullable' === $name);
    if ($reader->resolve($request, $metadata) !== $expected) {
        throw new RuntimeException('Unexpected initial argument.');
    }
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $reader->resolve($request, $metadata);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if ($result !== $expected) {
        throw new RuntimeException('Unexpected resolved argument.');
    }
}

$resolver = new ArgumentResolver();
$request = new Request(attributes: ['id' => '007', 'active' => 'yes', 'tags' => ['php', 'rust']]);
$controller = static fn (int $id, Request $request, bool $active, string ...$tags) => null;
$expected = [7, $request, true, 'php', 'rust'];
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $arguments = $resolver->getArguments($request, $controller);
    if ($arguments !== $expected) {
        throw new RuntimeException('Unexpected controller arguments.');
    }
}
$results['controller'] = (hrtime(true) - $start) / $iterations;

echo json_encode($results, \JSON_THROW_ON_ERROR);
