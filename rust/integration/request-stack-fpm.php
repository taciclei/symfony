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
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$observed = false;
$stack = new class([new Request()]) extends RequestStack {
    public function push(Request $request): void
    {
        if (in_array('symfony_rust_stack_initialize', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
            $GLOBALS['observed'] = true;
        }
        parent::push($request);
    }
};
$stack->pop();
$initial = null === $stack->getCurrentRequest();
$initialFormat = Request::getMimeTypes('stack-custom');
$kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), $stack);
$headers = ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/json'];
$encode = static fn ($value) => json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
$respond = static fn ($value) => new Response($encode($value), 200, $headers);
$session = static function (string $id): Session {
    $session = new Session(new MockArraySessionStorage());
    $session->setId($id);

    return $session;
};
$request = Request::create('/main');
if ('missing' !== $mode) {
    $request->setSessionFactory(static fn () => $session('main'));
}
$request->attributes->set('_controller', static function (Request $current) use ($mode, $stack, $kernel, $respond, $encode, $headers, $session): Response {
    if ('nested' === $mode || 'exception' === $mode) {
        $child = Request::create('/child');
        $child->setSession($session('child'));
        $child->attributes->set('_controller', static function () use ($mode, $stack, $respond): Response {
            if ('exception' === $mode) {
                throw new RuntimeException('Child failed.');
            }

            return $respond([$stack->getCurrentRequest()->getPathInfo(), $stack->getMainRequest()->getPathInfo(), $stack->getParentRequest()->getPathInfo(), $stack->getSession()->getId()]);
        });
        try {
            $nested = json_decode($kernel->handle($child, HttpKernelInterface::SUB_REQUEST, false)->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (RuntimeException $error) {
            $nested = $error->getMessage();
        }

        return $respond([$nested, $stack->getCurrentRequest() === $current, $stack->getParentRequest(), $stack->getSession()->getId()]);
    }
    if ('missing' === $mode) {
        try {
            $stack->getSession();
        } catch (SessionNotFoundException $error) {
            return $respond([$error::class, $stack->getCurrentRequest() === $current]);
        }
    }
    if ('formats' === $mode) {
        $current->setFormat('stack-custom', ['application/stack']);
        $before = Request::getMimeTypes('stack-custom');
        $stack->resetRequestFormats();
        $stack->resetRequestFormats();

        return $respond([$before, Request::getMimeTypes('stack-custom')]);
    }
    if ('clone' === $mode) {
        $copy = clone $stack;
        $removed = $copy->pop();

        return $respond([$removed === $current, $copy->getCurrentRequest(), $stack->getCurrentRequest() === $current]);
    }
    if ('streamed' === $mode || 'streamed-failure' === $mode) {
        return new StreamedResponse(static function () use ($mode, $stack, $encode): void {
            echo $encode([$stack->getCurrentRequest()->getPathInfo(), $stack->getParentRequest(), $stack->getSession()->getId()]);
            if ('streamed-failure' === $mode) {
                throw new RuntimeException('Stream failed.');
            }
        }, 200, $headers);
    }

    return $respond([$stack->getMainRequest() === $current, $stack->getParentRequest(), $stack->getSession()->getId()]);
});
$response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
$afterHandle = null === $stack->getCurrentRequest();
$error = null;
try {
    $response->send(false);
} catch (RuntimeException $exception) {
    $error = $exception->getMessage();
}
file_put_contents($_SERVER['SYMFONY_STACK_RESULT'], json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'initial' => $initial, 'initial_format' => $initialFormat, 'after_handle' => $afterHandle, 'after_send' => null === $stack->getCurrentRequest(), 'error' => $error], \JSON_THROW_ON_ERROR));
