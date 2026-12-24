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
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;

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

foreach ([Request::class, ArgumentResolver::class, ArgumentMetadata::class, ArgumentMetadataFactory::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class ChainedController
{
    public function __invoke(int $id, string $locale, bool $enabled): void
    {
    }

    public function show($id, $locale, $enabled): void
    {
    }
}

final class CustomArgumentSource implements ValueResolverInterface
{
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        yield 'user';
    }
}

$service = new ChainedController();
$request = new Request(attributes: ['id' => '0042', 'locale' => 'fr', 'enabled' => 'on', 'value' => null, 'rest' => [5, 6], 'other' => 3.5]);
$one = static fn ($id) => null;
$typed = static fn (int $id) => null;
$three = static fn (int $id, string $locale, bool $enabled) => null;
$raw = static fn ($id, $locale, $enabled) => null;
$missing = static fn (string $language = 'de') => null;
$values = ['0042', 'fr', 'on'];
$expected = [42, 'fr', true];
$default = new ArgumentResolver();
$custom = new ArgumentResolver(null, [new CustomArgumentSource(), new RequestAttributeValueResolver()]);
$after = new ArgumentResolver(null, [new RequestAttributeValueResolver(), new CustomArgumentSource()]);
$keys = new ArgumentResolver(null, ['request' => new RequestAttributeValueResolver()]);
$cache = new ArgumentResolver(new ArgumentMetadataFactory([
    ChainedController::class.'::__invoke@'.ChainedController::class => [
        ['id', 'int', false, null, false, [], 'invoke'],
        ['locale', 'string', false, null, false, [], 'invoke'],
        ['enabled', 'bool', false, null, false, [], 'invoke'],
    ],
]));
$cases = [
    'zero' => [$default, static fn () => null, []],
    'one' => [$default, $one, ['0042']],
    'int' => [$default, $typed, [42]],
    'three' => [$default, $raw, $values],
    'typed' => [$default, $three, $expected],
    'four' => [$default, static fn (int $id, string $locale, bool $enabled, float $other) => null, [42, 'fr', true, 3.5]],
    'nullable' => [$default, static fn (?int $value) => null, [null]],
    'method' => [$default, [$service, 'show'], $values],
    'invokable' => [$default, $service, $expected],
    'cache' => [$cache, $service, $expected],
    'request' => [$default, static fn (Request $request) => null, [$request]],
    'default' => [$default, $missing, ['de']],
    'partial' => [$default, static fn (int $id, string $locale, string $lang = 'de') => null, [42, 'fr', 'de']],
    'variadic' => [$default, static fn (...$rest) => null, [5, 6]],
    'with tail' => [$default, static fn ($id, ...$rest) => null, ['0042', 5, 6]],
    'custom first' => [$custom, $one, ['user']],
    'custom next' => [$after, $one, ['0042']],
    'custom fallback' => [$after, $missing, ['user']],
    'named key' => [$keys, $typed, [42]],
];
$results = [];
foreach ($cases as $name => [$resolver, $controller, $expected]) {
    $first = $resolver->getArguments($request, $controller);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $resolver->getArguments($request, $controller);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if ($first !== $expected || $result !== $expected) {
        throw new RuntimeException('Unexpected argument values for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
