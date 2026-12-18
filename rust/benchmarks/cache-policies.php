<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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

foreach ([HeaderBag::class, Response::class, ResponseHeaderBag::class, Cookie::class, JsonResponse::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected response source for '.$class);
    }
}

$date = 'Sun, 06 Nov 1994 08:49:37 GMT';
$plain = ['Date' => $date];
$fields = $plain + ['Content-Type' => 'application/json', 'X-Request-Id' => 'abc'];
$request = Request::create('https://api.test/path/42');
$ok = new Response('body', 200, $fields);
$props = [
    'Age' => '5',
    'Cache-Control' => 's-maxage=60, max-age=30, public, immutable',
    'Vary' => ['Origin, Accept', 'Accept-Language'],
    'ETag' => '"v1"',
    'Last-Modified' => $date,
];
$cached = new Response('body', 200, $props + $fields);
$hit = Request::create('https://api.test/path/42', server: ['HTTP_IF_NONE_MATCH' => 'W/"v1"']);
$miss = Request::create('https://api.test/path/42', server: ['HTTP_IF_NONE_MATCH' => '"v2"']);
$dt = new DateTimeImmutable($date);
$expired = new Response('body', 200, ['Age' => '60'] + $props + $fields);
$revalidate = new Response('body', 200, ['Cache-Control' => 'must-revalidate'] + $plain);
$cases = [
    'policyHasMaxAge' => [static fn () => $cached->headers->hasCacheControlDirective('max-age'), true],
    'policyHasVary' => [static fn () => $cached->hasVary(), true],
    'policyVary' => [static fn () => $cached->getVary(), ['Origin', 'Accept', 'Accept-Language']],
    'policyNoVary' => [static fn () => $ok->getVary(), []],
    'policyAge' => [static fn () => $cached->getAge(), 5],
    'policyTtl' => [static fn () => $cached->getTtl(), 55],
    'policyNoTtl' => [static fn () => $ok->getTtl(), null],
    'policyFresh' => [static fn () => $cached->isFresh(), true],
    'policyNoFresh' => [static fn () => $ok->isFresh(), false],
    'policyImmutable' => [static fn () => $cached->isImmutable(), true],
    'policyPublic' => [static fn () => $cached->isCacheable(), true],
    'policyPrivate' => [static fn () => $ok->isCacheable(), false],
    'policyValidator' => [static fn () => $cached->isValidateable(), true],
    'policyNoValidator' => [static fn () => $ok->isValidateable(), false],
    'policyEtag' => [static fn () => $cached->getEtag(), '"v1"'],
    'policyGetDate' => [static fn () => $cached->getDate()->getTimestamp(), 784111777],
    'policyLastModified' => [static fn () => $cached->getLastModified()->getTimestamp(), 784111777],
    'policySetPrivate' => [static fn () => (clone $cached)->setPrivate()->headers->get('Cache-Control'), 'immutable, max-age=30, private, s-maxage=60'],
    'policySetPublic' => [static fn () => (clone $cached)->setPublic()->headers->get('Cache-Control'), 'immutable, max-age=30, public, s-maxage=60'],
    'policySetMaxAge' => [static fn () => (clone $cached)->setMaxAge(42)->headers->get('Cache-Control'), 'immutable, max-age=42, public, s-maxage=60'],
    'policySetSharedMaxAge' => [static fn () => (clone $cached)->setSharedMaxAge(42)->headers->get('Cache-Control'), 'immutable, max-age=30, public, s-maxage=42'],
    'policySetEtag' => [static fn () => (clone $cached)->setEtag('v2', true)->headers->get('ETag'), 'W/"v2"'],
    'policySetDate' => [static fn () => (clone $cached)->setDate($dt)->headers->get('Date'), $date],
    'policySetOptions' => [static fn () => (clone $ok)->setCache(['max_age' => 120, 'etag' => 'v2', 'public' => true])->headers->all(), ['date' => [$date], 'content-type' => ['application/json'], 'x-request-id' => ['abc'], 'cache-control' => ['max-age=120, public'], 'etag' => ['"v2"']]],
    'policySetVary' => [static fn () => (clone $cached)->setVary('Accept', false)->getVary(), ['Origin', 'Accept', 'Accept-Language', 'Accept']],
    'policySetNotModified' => [static fn () => (clone $cached)->setNotModified()->headers->all(), ['age' => ['5'], 'cache-control' => ['immutable, max-age=30, public, s-maxage=60'], 'vary' => ['Origin, Accept', 'Accept-Language'], 'etag' => ['"v1"'], 'date' => [$date], 'x-request-id' => ['abc']]],
    'policyConditionalHit' => [static fn () => (clone $cached)->isNotModified($hit), true],
    'policyConditionalMiss' => [static fn () => (clone $cached)->isNotModified($miss), false],
    'policyNoValidatorMatch' => [static fn () => $ok->isNotModified($miss), false],
    'policySessionCookie' => [static fn () => (string) new Cookie('id', 'test 123'), 'id=test%20123; path=/; httponly; samesite=lax'],
    'policyDefaultHtml' => [static fn () => (string) (new Response('html', 200, $plain))->prepare($request), "HTTP/1.1 200 OK\r\nCache-Control: no-cache, private\r\nContent-Type:  text/html; charset=utf-8\r\nDate:          $date\r\n\r\nhtml"],
    'policyDefaultJson' => [static fn () => (string) (new JsonResponse(['id' => 42], 200, $plain))->prepare($request), "HTTP/1.1 200 OK\r\nCache-Control: no-cache, private\r\nContent-Type:  application/json\r\nDate:          $date\r\n\r\n{\"id\":42}"],
    'policyNoDirective' => [static fn () => $cached->headers->hasCacheControlDirective('missing'), false],
    'policyRevalidate' => [static fn () => $revalidate->mustRevalidate(), true],
    'policyExpired' => [static fn () => $expired->getTtl(), 0],
    'policyRemoveImmutable' => [static fn () => (clone $cached)->setImmutable(false)->headers->get('Cache-Control'), 'max-age=30, public, s-maxage=60'],
    'policyNewShared' => [static fn () => (new Response('x', 200, $plain))->setSharedMaxAge(600)->getMaxAge(), 600],
    'policyNewPrivate' => [static fn () => (new Response('x', 200, $plain))->setPrivate()->setMaxAge(30)->headers->get('Cache-Control'), 'max-age=30, private'],
    'policyNewJson' => [static fn () => (new JsonResponse(['id' => 42], 200, $plain))->setCache(['max_age' => 90, 'public' => true, 'etag' => 'v1'])->prepare($request)->getEtag(), '"v1"'],
    'policyNewConditional' => [static fn () => (new Response('body', 200, $plain))->setEtag('v1')->isNotModified($hit), true],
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
