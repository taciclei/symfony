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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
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

foreach ([EventDispatcher::class, Request::class, RequestStack::class, Response::class, HttpKernel::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach (['plain', 'early', 'response', 'nested', 'exception', 'observed', 'controller', 'all'] as $name) {
    $stack = new RequestStack();
    $dispatcher = new EventDispatcher();
    $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $stack);
    $expected = $original = new Response('body');
    $controller = static fn () => $original;
    $finished = $terminated = 0;
    if ('early' === $name) {
        $expected = new Response('early');
        $dispatcher->addListener(KernelEvents::REQUEST, static fn (RequestEvent $event) => $event->setResponse($expected));
    } elseif ('response' === $name) {
        $expected = new Response('replaced');
        $dispatcher->addListener(KernelEvents::RESPONSE, static fn (ResponseEvent $event) => $event->setResponse($expected));
    } elseif ('nested' === $name) {
        $inner = new Request(attributes: ['_controller' => $controller]);
        $controller = static fn () => $kernel->handle($inner, HttpKernel::SUB_REQUEST);
    } elseif ('exception' === $name) {
        $controller = static fn () => throw new RuntimeException('expected.');
        $expected = new Response('handled', 500);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse($expected));
    }

    if ('controller' === $name || 'all' === $name) {
        $dispatcher->addListener(KernelEvents::CONTROLLER, static fn () => null);
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static fn () => null);
    }
    if ('observed' === $name || 'all' === $name) {
        $dispatcher->addListener(KernelEvents::REQUEST, static fn () => null);
        $dispatcher->addListener(KernelEvents::RESPONSE, static fn () => null);
        $dispatcher->addListener(KernelEvents::FINISH_REQUEST, static function () use (&$finished) { ++$finished; });
        $dispatcher->addListener(KernelEvents::TERMINATE, static function () use (&$terminated) { ++$terminated; });
    }

    $request = new Request(attributes: ['_controller' => $controller]);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if ($response !== $expected || null !== $stack->getCurrentRequest()) {
            throw new RuntimeException('Unexpected response or stack state for '.$name);
        }
    }

    $results[$name] = (hrtime(true) - $start) / $iterations;
    if (('observed' === $name || 'all' === $name) && ($iterations + 100 !== $finished || $finished !== $terminated)) {
        throw new RuntimeException('Incomplete listener sequence.');
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
