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

foreach ([Response::class, ResponseHeaderBag::class, Cookie::class, JsonResponse::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected response source for '.$class);
    }
}

$date = 'Sun, 06 Nov 1994 08:49:37 GMT';
$plain = ['Date' => $date];
$fields = $plain + ['Content-Type' => 'application/json', 'X-Request-Id' => 'abc'];
$preserved = ['Date' => [$date], 'Content-Type' => ['application/json'], 'X-Request-Id' => ['abc'], 'Cache-Control' => ['no-cache, private']];
$normalized = array_change_key_case($preserved);
$headers = new ResponseHeaderBag($fields);
$request = Request::create('https://api.test/path/42');
$ok = new Response('body', 200, $fields);
$empty = new Response(null, 204, $plain);
$cache = new Response('body', 200, ['Cache-Control' => 'private, max-age=60'] + $fields);
$shared = new Response('body', 200, ['Cache-Control' => 'max-age=90, s-maxage=120'] + $fields);
$redirect = new Response('', 302, ['Location' => '/target'] + $plain);
$client = new Response('bad', 400, $fields);
$server = new Response('error', 503, $plain);
$json = new JsonResponse(['id' => 42], 200, $fields);
$cookie = new Cookie('key', 'a b+');
$withCookie = clone $ok;
$withCookie->headers->setCookie($cookie);
$lines = "Cache-Control: no-cache, private\r\nContent-Type:  application/json\r\nDate:          $date\r\n";
$identifier = "X-Request-Id:  abc\r\n";
$line = 'key=a%20b%2B; path=/; httponly; samesite=lax';
$wire = "HTTP/1.0 200 OK\r\n".$lines.$identifier."\r\n";
$cases = [
    'responseStatus' => [static fn () => $ok->setStatusCode(200)->getStatusCode(), 200],
    'responseCustom' => [static fn () => $client->setStatusCode(400, 'Wrong')->getStatusCode(), 400],
    'responseOk' => [static fn () => $ok->isOk(), true],
    'responseSuccess' => [static fn () => $ok->isSuccessful(), true],
    'responseRedirectClass' => [static fn () => $redirect->isRedirection(), true],
    'responseLocation' => [static fn () => $redirect->isRedirect('/target'), true],
    'responseClient' => [static fn () => $client->isClientError(), true],
    'responseServer' => [static fn () => $server->isServerError(), true],
    'responseEmpty' => [static fn () => $empty->isEmpty(), true],
    'responseInvalid' => [static fn () => $empty->isInvalid(), false],
    'responseHeadersNew' => [static fn () => (new ResponseHeaderBag())->get('Cache-Control'), 'no-cache, private'],
    'responseHeadersDate' => [static fn () => (new ResponseHeaderBag($plain))->all(), ['date' => [$date], 'cache-control' => ['no-cache, private']]],
    'responseHeadersFields' => [static fn () => (new ResponseHeaderBag($fields))->all(), $normalized],
    'responseHeadersEtag' => [static fn () => (new ResponseHeaderBag(['ETag' => '"v1"', 'Expires' => $date] + $plain))->get('Cache-Control'), 'private, must-revalidate'],
    'responseHeadersExplicit' => [static fn () => (new ResponseHeaderBag(['Cache-Control' => 'private, max-age=60'] + $fields))->get('Cache-Control'), 'max-age=60, private'],
    'responseHeadersCase' => [static fn () => $headers->allPreserveCase(), $preserved],
    'responseHeadersSend' => [static fn () => $headers->allPreserveCaseWithoutCookies(), $preserved],
    'responseHeadersRender' => [static fn () => (string) $headers, $lines.$identifier],
    'responseCookie' => [static fn () => (string) $cookie, $line],
    'responseCookieHeaders' => [static fn () => (string) $withCookie->headers, $lines."Set-Cookie:    $line\r\n".$identifier],
    'responseCookieRender' => [static fn () => (string) $withCookie, "HTTP/1.0 200 OK\r\n".$lines."Set-Cookie:    $line\r\n".$identifier."\r\nbody"],
    'responseRender' => [static fn () => (string) $ok, $wire.'body'],
    'responseRenderJson' => [static fn () => (string) $json, $wire.'{"id":42}'],
    'responseMaxAge' => [static fn () => $cache->getMaxAge(), 60],
    'responseSharedAge' => [static fn () => $shared->getMaxAge(), 120],
    'responseNoAge' => [static fn () => $ok->getMaxAge(), null],
    'responseNewStatus' => [static fn () => (new Response('body', 201, $headers))->getStatusCode(), 201],
    'responseNewFields' => [static fn () => (new Response('body', 201, $fields))->headers->all(), $normalized],
    'responseNewRender' => [static fn () => (string) new Response('body', 200, $fields), $wire.'body'],
    'responseNewJson' => [static fn () => (string) new JsonResponse(['id' => 42], 200, $fields), $wire.'{"id":42}'],
    'responsePrepare' => [static fn () => (string) (new Response('body', 200, $fields))->prepare($request), "HTTP/1.1 200 OK\r\n".$lines.$identifier."\r\nbody"],
    'responsePrepareJson' => [static fn () => (string) (new JsonResponse(['id' => 42], 200, $fields))->prepare($request), "HTTP/1.1 200 OK\r\n".$lines.$identifier."\r\n".'{"id":42}'],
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
