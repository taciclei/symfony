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

foreach ([Request::class, ArgumentMetadata::class, ArgumentMetadataFactory::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class MarkerArgument
{
    public function __construct(public string $value)
    {
    }
}

final class ParameterCandidate
{
    public function __invoke(int $id, Request $request): void
    {
    }

    public function none(): void
    {
    }

    public function one(string $id): void
    {
    }

    public function three(Request $request, int $id, ?string $locale): void
    {
    }

    public function six($id, array $items, int|float $price, self $other, bool $live, string ...$tags): void
    {
    }

    public function defaults(string $locale = 'en', int $page = 1): void
    {
    }

    public function attr(#[MarkerArgument('locale')] string $locale, int $id): void
    {
    }

    public function complex(Request $request, #[MarkerArgument('id')] int $id, ?stdClass $settings = new stdClass()): void
    {
    }
}

$factory = new ArgumentMetadataFactory();
$object = new ParameterCandidate();
$cases = [
    'zero' => [[$object, 'none'], null, []],
    'one' => [[$object, 'one'], null, ['id']],
    'three' => [[$object, 'three'], null, ['request', 'id', 'locale']],
    'six' => [[$object, 'six'], null, ['id', 'items', 'price', 'other', 'live', 'tags']],
    'variadic' => [[$object, 'six'], new ReflectionMethod($object, 'six'), ['id', 'items', 'price', 'other', 'live', 'tags']],
    'invokable' => [$object, null, ['id', 'request']],
    'method' => [[$object, 'three'], new ReflectionMethod($object, 'three'), ['request', 'id', 'locale']],
    'function' => ['strlen', null, ['string']],
    'named' => [$object->one(...), null, ['id']],
    'closure' => [static fn (int $id, Request $request) => null, null, ['id', 'request']],
    'empty closure' => [static fn () => null, null, []],
    'defaults' => [[$object, 'defaults'], null, ['locale', 'page']],
    'attribute' => [[$object, 'attr'], null, ['locale', 'id']],
    'mixed' => [[$object, 'complex'], null, ['request', 'id', 'settings']],
];
$results = [];
foreach ($cases as $name => [$controller, $reflector, $expected]) {
    $first = $factory->createArgumentMetadata($controller, $reflector);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $factory->createArgumentMetadata($controller, $reflector);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if ($expected !== array_map(static fn (ArgumentMetadata $item) => $item->getName(), $result) || $first != $result || ($result && $first[0] === $result[0])) {
        throw new RuntimeException('Unexpected metadata for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
