<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernel;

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

foreach ([EventDispatcher::class, Request::class, HttpKernel::class, ControllerArgumentsEvent::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

class NamedArgumentController
{
    public function __invoke(int $id): void
    {
    }

    public function detail(string $slug): void
    {
    }

    public function listItems(int $page, ?string $lang, array $filters): void
    {
    }

    public static function lookup(string $code, string ...$labels): void
    {
    }
}

final class ChildNamedArgumentController extends NamedArgumentController
{
}

$service = new ChildNamedArgumentController();
$kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver());
$request = new Request();
$triple = static fn ($page, $lang, $filters) => null;
$labels = static fn ($code, ...$labels) => null;
$optional = static fn ($page = 1, $lang = 'en') => null;
$default = static fn ($config = new stdClass()) => null;
$ref = 37;
$cases = [
    'zero' => [static fn () => null, [], []],
    'one' => [static fn ($id) => null, [42], ['id' => 42]],
    'three' => [$triple, [2, null, []], ['page' => 2, 'lang' => null, 'filters' => []]],
    'method' => [[$service, 'detail'], ['test'], ['slug' => 'test']],
    'inherited' => [[$service, 'listItems'], [3, 'fr', []], ['page' => 3, 'lang' => 'fr', 'filters' => []]],
    'static' => [ChildNamedArgumentController::class.'::lookup', ['ref', 'a', 'b'], ['code' => 'ref', 'labels' => ['a', 'b']]],
    'invokable' => [$service, [7], ['id' => 7]],
    'first class' => [$service->detail(...), ['book'], ['slug' => 'book']],
    'variadic' => [$labels, ['item', 2, 4], ['code' => 'item', 'labels' => [2, 4]]],
    'empty tail' => [$labels, ['item'], ['code' => 'item', 'labels' => []]],
    'references' => [$labels, [&$ref, &$ref], ['code' => 37, 'labels' => [37]]],
    'defaults' => [$optional, [], ['page' => 1, 'lang' => 'en']],
    'supplied' => [$optional, [null, 'nl'], ['page' => null, 'lang' => 'nl']],
    'object default' => [$default, [], ['config' => new stdClass()]],
    'sparse' => [$triple, [2 => []], ['filters' => []]],
    'keyed tail' => [$labels, ['item', 8 => 1, 'extra' => 2], ['code' => 'item', 'labels' => [1, 'extra' => 2]]],
    'internal' => ['strlen', ['text'], ['string' => 'text']],
    'cached' => [$triple, [2, null, []], ['page' => 2, 'lang' => null, 'filters' => []]],
];
$results = [];
foreach ($cases as $name => [$controller, $values, $expected]) {
    $event = new ControllerArgumentsEvent($kernel, $controller, $values, $request, 1);
    $first = $event->getNamedArguments();
    $cached = 'cached' === $name;
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if (!$cached) {
            $event->setArguments($values);
        }
        $result = $event->getNamedArguments();
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if ('object default' === $name) {
        if ($first != $expected || $result != $expected || $first['config'] === $result['config']) {
            throw new RuntimeException('Default value must be fresh.');
        }
    } elseif ($first !== $expected || $result !== $expected) {
        throw new RuntimeException('Unexpected argument values for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
