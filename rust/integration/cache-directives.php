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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$internal = $native && !ini_get('opcache.preload');
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

foreach ([HeaderBag::class, ResponseHeaderBag::class] as $class) {
    foreach (['getCacheControlDirective', 'hasCacheControlDirective'] as $name) {
        $method = new ReflectionMethod($class, $name);
        if ($method->isInternal() !== $internal || $method->getDeclaringClass()->getName() !== $class
            || 1 !== $method->getNumberOfRequiredParameters() || 'key' !== $method->getParameters()[0]->getName()
            || 'string' !== (string) $method->getParameters()[0]->getType()) {
            throw new LogicException('Unexpected directive method.');
        }
    }
}
foreach (['isImmutable', 'mustRevalidate'] as $name) {
    $method = new ReflectionMethod(Response::class, $name);
    if ($method->isInternal() !== $internal || 0 !== $method->getNumberOfParameters() || 'bool' !== (string) $method->getReturnType()) {
        throw new LogicException('Unexpected response cache predicate.');
    }
}
for ($i = 0; $i < 2; ++$i) {
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/CacheControlMethods.php';
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/ResponseCacheMethods.php';
}

$bag = new HeaderBag();
$response = new Response();
$raw = new ReflectionProperty(HeaderBag::class, 'cacheControl');
$computed = new ReflectionProperty(ResponseHeaderBag::class, 'computedCacheControl');
for ($i = 0; $i < 4096; ++$i) {
    $immutable = (bool) ($i & 1);
    $mode = $i % 3;
    $value = (string) $i;
    $map = match ($mode) {
        0 => [],
        1 => ['must-revalidate' => false],
        2 => ['proxy-revalidate' => null],
    };
    if ($immutable) {
        $map['immutable'] = null;
    }
    $raw->setValue($bag, ['max-age' => &$value]);
    $computed->setValue($response->headers, $map + ['max-age' => $value]);
    $value = 'raw';
    if (!$bag->hasCacheControlDirective('max-age') || 'raw' !== $bag->getCacheControlDirective('max-age')
        || $response->headers->getCacheControlDirective(key: 'max-age') !== (string) $i
        || $response->headers->hasCacheControlDirective('immutable') !== $immutable
        || $response->isImmutable() !== $immutable || $response->mustRevalidate() !== (0 !== $mode)) {
        throw new LogicException('A cache directive read returned stale data.');
    }
}
