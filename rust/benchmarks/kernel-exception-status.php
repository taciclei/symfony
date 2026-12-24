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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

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

foreach ([EventDispatcher::class, Request::class, Response::class, HttpKernel::class, ExceptionEvent::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$cases = [
    'ok' => [200, 500],
    'created' => [201, 201],
    'empty' => [204, 500],
    'multiple' => [300, 500],
    'redirect' => [302, 302],
    'not modified' => [304, 500],
    'temporary' => [307, 307],
    'permanent' => [308, 308],
    'client' => [404, 404],
    'server' => [503, 503],
    'http' => [200, 409],
    'http redirect' => [303, 303],
    'replaced' => [200, 410],
    'allowed' => [200, 200],
    'json' => [200, 500],
    'subrequest' => [206, 500],
];
$results = [];
foreach ($cases as $name => [$initial, $expected]) {
    $stack = new RequestStack();
    $dispatcher = new EventDispatcher();
    $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $stack);
    $response = 'json' === $name ? new JsonResponse([], $initial) : new Response('body', $initial);
    $failure = str_starts_with($name, 'http') ? new HttpException(409, headers: ['X-Problem' => 'conflict']) : new RuntimeException('expected');
    $replacement = new HttpException(410, headers: ['X-Problem' => 'gone']);
    $controller = static fn () => throw $failure;
    $request = new Request(attributes: ['_controller' => $controller]);
    $type = 'subrequest' === $name ? HttpKernel::SUB_REQUEST : HttpKernel::MAIN_REQUEST;
    $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use ($response, $name, $replacement) {
        if ('allowed' === $name) {
            $event->allowCustomResponseCode();
        }
        if ('replaced' === $name) {
            $event->setThrowable($replacement);
        }
        $event->setResponse($response);
    });
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($initial !== $expected) {
            $response->setStatusCode($initial);
        }
        $result = $kernel->handle($request, $type);
        if ($response !== $result || $expected !== $response->getStatusCode() || null !== $stack->getCurrentRequest()) {
            throw new RuntimeException('Unexpected result for '.$name);
        }
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    $problem = match ($name) {
        'http' => 'conflict',
        'replaced' => 'gone',
        default => null,
    };
    if ($problem !== $response->headers->get('X-Problem')) {
        throw new RuntimeException('Unexpected response headers for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
