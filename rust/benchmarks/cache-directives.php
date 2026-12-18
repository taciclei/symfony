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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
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

foreach ([HeaderBag::class, ResponseHeaderBag::class, Response::class, JsonResponse::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected directive source for '.$class);
    }
}

$fields = ['Cache-Control' => 'public, max-age=60, immutable, proxy-revalidate'];
$plain = new HeaderBag($fields);
$empty = new HeaderBag();
$computed = new ResponseHeaderBag($fields);
$implicit = new ResponseHeaderBag();
$child = new class($fields) extends ResponseHeaderBag {};
$proxy = new Response('body', 200, $computed);
$other = new Response();
$json = new JsonResponse([], 200, $fields);
$numeric = new HeaderBag();
$numeric->addCacheControlDirective('1', 'one');

$cases = [
    'rawDirectiveHit' => [static fn () => $plain->hasCacheControlDirective('max-age'), true],
    'rawDirectiveMiss' => [static fn () => $empty->hasCacheControlDirective('max-age'), false],
    'rawDirectiveString' => [static fn () => $plain->getCacheControlDirective('max-age'), '60'],
    'rawDirectiveFlag' => [static fn () => $plain->getCacheControlDirective('public'), true],
    'rawDirectiveAbsent' => [static fn () => $plain->getCacheControlDirective('missing'), null],
    'rawDirectiveNumeric' => [static fn () => $numeric->getCacheControlDirective('1'), 'one'],
    'computedDirectiveString' => [static fn () => $computed->getCacheControlDirective('max-age'), '60'],
    'computedDirectiveFlag' => [static fn () => $implicit->getCacheControlDirective('private'), true],
    'computedDirectiveAbsent' => [static fn () => $computed->getCacheControlDirective('missing'), null],
    'inheritedDirectiveHas' => [static fn () => $child->hasCacheControlDirective(key: 'immutable'), true],
    'inheritedDirectiveGet' => [static fn () => $child->getCacheControlDirective('max-age'), '60'],
    'responseProxyRevalidate' => [static fn () => $proxy->mustRevalidate(), true],
    'responseNoRevalidation' => [static fn () => $other->mustRevalidate(), false],
    'responseMutable' => [static fn () => $other->isImmutable(), false],
    'jsonImmutable' => [static fn () => $json->isImmutable(), true],
    'jsonProxyRevalidate' => [static fn () => $json->mustRevalidate(), true],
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
