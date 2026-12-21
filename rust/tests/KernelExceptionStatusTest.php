<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

final class KernelExceptionStatusTest extends TestCase
{
    public function testTheListenerKeepsErrorsAndRedirectsButNotOtherStatusCodes()
    {
        $stack = new RequestStack();
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver(), $stack);
        $request = new Request(attributes: ['_controller' => static fn () => throw new RuntimeException('failed')]);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$response) {
            $event->setResponse($response);
        });
        foreach (range(100, 599) as $code) {
            $response = new Response('', $code);
            self::assertSame($response, $kernel->handle($request));
            $keep = $code >= 400 || in_array($code, [201, 301, 302, 303, 307, 308], true);
            self::assertSame($keep ? $code : 500, $response->getStatusCode(), 'Status '.$code);
            self::assertNull($stack->getCurrentRequest());
        }
    }

    public function testReplacementHeadersAreAppliedOnlyWhenTheStatusIsReplaced()
    {
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver());
        $controller = static fn () => throw new HttpException(401, headers: ['X-Failure' => 'original']);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$response, &$allowed) {
            $event->setThrowable(new HttpException(409, headers: ['X-Failure' => 'replaced']));
            if ($allowed) {
                $event->allowCustomResponseCode();
            }
            $event->setResponse($response);
        });
        foreach ([[200, false, 409], [201, false, 201], [204, true, 204], [302, false, 302], [304, false, 409], [400, false, 400], [500, false, 500]] as [$initial, $allowed, $expected]) {
            $response = new Response('', $initial, ['X-Failure' => 'listener']);
            $result = $kernel->handle(new Request(attributes: ['_controller' => $controller]));
            self::assertSame($response, $result);
            self::assertSame($expected, $result->getStatusCode());
            self::assertSame(409 === $expected ? 'replaced' : 'listener', $result->headers->get('X-Failure'));
        }
    }

    public function testVirtualPredicatesKeepTheirOrderAndShortCircuit()
    {
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver());
        $request = new Request(attributes: ['_controller' => static fn () => throw new RuntimeException('failed')]);
        $response = new class extends Response {
            public array $calls = [];
            public string $stop;

            public function isClientError(): bool
            {
                $this->calls[] = 'client';

                return 'client' === $this->stop;
            }

            public function isServerError(): bool
            {
                $this->calls[] = 'server';

                return 'server' === $this->stop;
            }

            public function isRedirect(?string $location = null): bool
            {
                $this->calls[] = 'redirect';

                return 'redirect' === $this->stop;
            }
        };
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use ($response) {
            if ('custom' === $response->stop) {
                $event->allowCustomResponseCode();
            }
            $event->setResponse($response);
        });
        foreach (['custom' => [], 'client' => ['client'], 'server' => ['client', 'server'], 'redirect' => ['client', 'server', 'redirect'], 'none' => ['client', 'server', 'redirect']] as $stop => $calls) {
            $response->stop = $stop;
            $response->calls = [];
            $response->setStatusCode(200);
            self::assertSame($response, $kernel->handle($request));
            self::assertSame($calls, $response->calls);
            self::assertSame('none' === $stop ? 500 : 200, $response->getStatusCode());
        }
    }

    public function testNestedErrorResponseReturnsToItsParentBeforeFinishing()
    {
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver(), $stack = new RequestStack());
        $inner = new Request(attributes: ['_controller' => static fn () => throw new HttpException(451)]);
        $outer = new Request();
        $trace = [];
        $outer->attributes->set('_controller', static function () use ($kernel, $inner, $stack, $outer, &$trace) {
            $response = $kernel->handle($inner, HttpKernel::SUB_REQUEST);
            self::assertSame($outer, $stack->getCurrentRequest());
            $trace[] = 'parent';

            return $response;
        });
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$trace, $inner, $stack, $outer) {
            self::assertSame($inner, $stack->getCurrentRequest());
            self::assertSame($outer, $stack->getParentRequest());
            $trace[] = 'exception';
            $event->setResponse(new Response());
        });
        $dispatcher->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use (&$trace) {
            $trace[] = $event->getResponse()->getStatusCode();
        });
        $dispatcher->addListener(KernelEvents::FINISH_REQUEST, static function (FinishRequestEvent $event) use (&$trace, $stack) {
            self::assertSame($event->getRequest(), $stack->getCurrentRequest());
            $trace[] = $event->isMainRequest() ? 'main' : 'sub';
        });
        self::assertSame(451, $kernel->handle($outer)->getStatusCode());
        self::assertSame(['exception', 451, 'sub', 'parent', 451, 'main'], $trace);
        self::assertNull($stack->getCurrentRequest());
    }
}
