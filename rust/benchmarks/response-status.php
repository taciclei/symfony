<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

foreach ([Response::class, JsonResponse::class, RedirectResponse::class, StreamedResponse::class, StreamedJsonResponse::class, BinaryFileResponse::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected response source for '.$class);
    }
}

$normal = new Response('', 103);
$json = new JsonResponse(null, 404);
$redirect = new RedirectResponse('/new', 308);
$stream = new StreamedResponse(null, 206);
$streamJson = new StreamedJsonResponse([], 200);
$file = new BinaryFileResponse(__FILE__);
$custom = new class('', 503) extends Response {};
$forbidden = new class('', 403) extends Response {};
$empty = new class('', 304) extends Response {};
$reference = new Response();
$code = 201;
Closure::bind(static function () use ($reference, &$code) {
    $reference->statusCode = &$code;
}, null, Response::class)();
$override = new class('', 400) extends Response {
    public function getStatusCode(): int
    {
        throw new LogicException('A status check must use the property.');
    }
};

$cases = [
    'statusEarlyHints' => [static fn () => $normal->isInformational(), true],
    'statusJsonMissing' => [static fn () => $json->isNotFound(), true],
    'statusRedirectClass' => [static fn () => $redirect->isRedirection(), true],
    'statusRedirectTarget' => [static fn () => $redirect->isRedirect('/new'), true],
    'statusRedirectOther' => [static fn () => $redirect->isRedirect('/old'), false],
    'statusStreamSuccess' => [static fn () => $stream->isSuccessful(), true],
    'statusStreamJsonOk' => [static fn () => $streamJson->isOk(), true],
    'statusBinaryOk' => [static fn () => $file->isOk(), true],
    'statusCustomServer' => [static fn () => $custom->isServerError(), true],
    'statusCustomClient' => [static fn () => $custom->isClientError(), false],
    'statusCustomForbidden' => [static fn () => $forbidden->isForbidden(), true],
    'statusCustomEmpty' => [static fn () => $empty->isEmpty(), true],
    'statusCustomInvalid' => [static fn () => $custom->isInvalid(), false],
    'statusGetter' => [static fn () => $override->isClientError(), true],
    'statusReference' => [static fn () => $reference->isRedirect(), true],
    'statusReassigned' => [static function () use ($reference, &$code) {
        $code = 304;
        $first = $reference->isEmpty();
        $code = 201;

        return $first && !$reference->isEmpty();
    }, true],
    'statusAlternating' => [static fn () => $redirect->isRedirection() && $stream->isSuccessful() && $json->isNotFound() && $custom->isServerError(), true],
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
