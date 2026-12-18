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
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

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

foreach ([HeaderBag::class, ResponseHeaderBag::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$long = str_repeat('X_Header-', 32).'Name';
$fields = [
    'Host' => 'example.test',
    'Content-Type' => 'application/json',
    'X-Flag' => ['on', 'off', null],
    'X-Null' => null,
    'X-Empty' => [],
    '12' => 'number',
    "X-\0\xff" => 'raw',
    $long => 'long',
];
$headers = new HeaderBag($fields);
$response = new ResponseHeaderBag($fields + ['Date' => 'Mon, 01 Jan 2024 00:00:00 GMT']);
$expected = [
    'host' => ['example.test'],
    'content-type' => ['application/json'],
    'x-flag' => ['on', 'off', null],
    'x-null' => [null],
    'x-empty' => [],
    12 => ['number'],
    "x-\0\xff" => ['raw'],
    str_repeat('x-header-', 32).'name' => ['long'],
    'date' => ['Mon, 01 Jan 2024 00:00:00 GMT'],
    'cache-control' => ['no-cache, private'],
];

$cases = [
    'fieldGet' => [static fn () => $headers->get('Content-Type'), 'application/json'],
    'fieldLower' => [static fn () => $headers->get('host'), 'example.test'],
    'fieldDefault' => [static fn () => $headers->get('X-Other', 'default'), 'default'],
    'fieldNull' => [static fn () => $headers->get('X_NULL', 'default'), null],
    'fieldEmpty' => [static fn () => $headers->get('X-Empty', 'default'), 'default'],
    'fieldNumeric' => [static fn () => $headers->get('12'), 'number'],
    'fieldBinary' => [static fn () => $headers->get("x_\0\xff"), 'raw'],
    'fieldLong' => [static fn () => $headers->get($long), 'long'],
    'fieldList' => [static fn () => $headers->all('X_Flag'), ['on', 'off', null]],
    'fieldMissing' => [static fn () => $headers->all('Missing'), []],
    'fieldPresent' => [static fn () => $headers->has('X_EMPTY'), true],
    'fieldAbsent' => [static fn () => $headers->has('Missing'), false],
    'fieldContains' => [static fn () => $headers->contains('X-Flag', 'off'), true],
    'fieldStrict' => [static fn () => $headers->contains('X-Flag', ''), false],
    'replyGet' => [static fn () => $response->get('Content_Type'), 'application/json'],
    'replyDefault' => [static fn () => $response->get('X-Other', 'default'), 'default'],
    'replyList' => [static fn () => $response->all('X_Flag'), ['on', 'off', null]],
    'replyMap' => [static fn () => $response->all(), $expected],
    'replyPresent' => [static fn () => $response->has('Content-Type'), true],
    'replyMissing' => [static fn () => $response->has('Missing'), false],
    'replyContains' => [static fn () => $response->contains('X-Flag', 'off'), true],
    'replyAlternate' => [static fn () => [$response->get('Content-Type'), $response->get('X_Flag')], ['application/json', 'on']],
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
