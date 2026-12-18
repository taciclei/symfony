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

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

if (!str_starts_with((new ReflectionClass(Request::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected Request source.');
}

$route = new Request(attributes: ['_format' => 'json']);
$child = new class(attributes: ['_format' => 'csv']) extends Request {
};
$empty = new Request();
$empty->getPreferredFormat();
$child->getPreferredFormat();
$route->getRequestFormat();

$cases = [
    'routeInherited' => [static fn () => $child->getRequestFormat(), 'csv'],
    'preferredInherited' => [static fn () => $child->getPreferredFormat(), 'csv'],
    'routeExplicitDefault' => [static fn () => $route->getRequestFormat('default'), 'json'],
    'routeEmptyDefault' => [static fn () => $empty->getRequestFormat(''), ''],
    'preferredEmptyDefault' => [static fn () => $empty->getPreferredFormat(), 'html'],
    'preferredFreshRoute' => [static fn () => (new Request(attributes: ['_format' => 'txt']))->getPreferredFormat(), 'txt'],
    'preferredFreshAccept' => [static fn () => (new Request(server: ['HTTP_ACCEPT' => 'application/ld+json']))->getPreferredFormat(), 'jsonld'],
    'routeReset' => [static function () use ($route) {
        $route->setRequestFormat(null);

        return $route->getRequestFormat();
    }, 'json'],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
