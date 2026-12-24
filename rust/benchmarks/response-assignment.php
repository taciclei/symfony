<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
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

foreach ([Response::class, JsonResponse::class, RedirectResponse::class, StreamedResponse::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected response source for '.$class);
    }
}

$response = new Response();
$json = new JsonResponse();
$redirect = new RedirectResponse('/target');
$stream = new StreamedResponse();
$child = new class extends Response {};
$binary = implode("\0", ['custom', 'text']);
$cases = [
    'statusRead' => [static fn () => $response->getStatusCode(), 200],
    'statusReadJson' => [static fn () => $json->getStatusCode(), 200],
    'statusReadRedirect' => [static fn () => $redirect->getStatusCode(), 302],
    'statusReadStream' => [static fn () => $stream->getStatusCode(), 200],
    'statusReadChild' => [static fn () => $child->getStatusCode(), 200],
    'statusWrite' => [static fn () => $response->setStatusCode(202), $response],
    'statusWriteJson' => [static fn () => $json->setStatusCode(201), $json],
    'statusWriteRedirect' => [static fn () => $redirect->setStatusCode(307), $redirect],
    'statusWriteStream' => [static fn () => $stream->setStatusCode(206), $stream],
    'statusWriteChild' => [static fn () => $child->setStatusCode(418), $child],
    'statusUnknown' => [static fn () => $response->setStatusCode(299)->getStatusCode(), 299],
    'statusEmpty' => [static fn () => $response->setStatusCode(204, '')->getStatusCode(), 204],
    'statusBinary' => [static fn () => $response->setStatusCode(200, $binary)->getStatusCode(), 200],
    'statusNamed' => [static fn () => $json->setStatusCode(text: 'custom', code: 201)->getStatusCode(), 201],
    'statusChanging' => [static fn () => $child->setStatusCode(404)->setStatusCode(200)->getStatusCode(), 200],
    'statusWriteAlternating' => [static fn () => $json->setStatusCode(200)->getStatusCode()
        + $redirect->setStatusCode(308)->getStatusCode()
        + $stream->setStatusCode(206)->getStatusCode()
        + $child->setStatusCode(202)->getStatusCode(), 916],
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
