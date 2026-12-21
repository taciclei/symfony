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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

final class KernelExceptionLifecycleTest extends TestCase
{
    public function testTheLiveStatusAndEachSubclassDecideTheResult()
    {
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver());
        $controller = static fn () => throw new HttpException(422);
        $request = new Request(attributes: ['_controller' => $controller]);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$candidate) {
            $event->setResponse($candidate);
        });
        $json = new JsonResponse();
        $custom = new class extends JsonResponse {
            public int $calls = 0;

            public function isRedirect(?string $location = null): bool
            {
                ++$this->calls;

                return true;
            }
        };
        foreach ([[$json, 201, 201], [$json, 200, 422], [$custom, 200, 200], [$json, 404, 404], [new Response(), 304, 422], [$custom, 502, 502], [$json, 204, 422]] as [$candidate, $initial, $expected]) {
            $candidate->setStatusCode($initial);
            self::assertSame($candidate, $kernel->handle($request));
            self::assertSame($expected, $candidate->getStatusCode());
        }
        self::assertSame(1, $custom->calls);
    }

    public function testCustomCodeSkipsEvenLazyInitialization()
    {
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver());
        $request = new Request(attributes: ['_controller' => static fn () => throw new HttpException(422)]);
        $reflection = new ReflectionClass(Response::class);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$allow, &$response) {
            if ($allow) {
                $event->allowCustomResponseCode();
            }
            $event->setResponse($response);
        });
        foreach ([true, false] as $allow) {
            $response = $reflection->newLazyGhost(static function (Response $target) {
                $target->__construct('lazy', 200);
            });
            self::assertSame($response, $kernel->handle($request));
            self::assertSame($allow, $reflection->isUninitializedLazyObject($response));
            self::assertSame($allow ? 200 : 422, $response->getStatusCode());
        }
    }

    public function testAnExceptionFromAPredicateReleasesTheChildRequest()
    {
        $stack = new RequestStack();
        $stack->push($parent = new Request());
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver(), $stack);
        $request = new Request(attributes: ['_controller' => static fn () => throw new RuntimeException('original')]);
        $failure = new LogicException('predicate');
        $response = new class($failure) extends Response {
            public function __construct(private Throwable $failure)
            {
                parent::__construct();
            }

            public function isServerError(): bool
            {
                throw $this->failure;
            }
        };
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$response) {
            $event->setResponse($response);
        });
        try {
            $kernel->handle($request, HttpKernel::SUB_REQUEST);
            self::fail('Expected the server error predicate to throw.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame($parent, $stack->getCurrentRequest());
        $response = new JsonResponse();
        self::assertSame(500, $kernel->handle($request, HttpKernel::SUB_REQUEST)->getStatusCode());
        self::assertSame($parent, $stack->pop());
        self::assertNull($stack->getCurrentRequest());
    }

    public function testAnErrorStreamRestoresTheRequestEvenWhenItsCallbackThrows()
    {
        $stack = new RequestStack();
        $stack->push($parent = new Request());
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver(), $stack);
        $request = new Request(attributes: ['_controller' => static fn () => throw new HttpException(410)]);
        $failure = new LogicException('stream');
        $stream = new StreamedResponse(static function () use ($stack, $parent, $request, $failure) {
            self::assertSame($request, $stack->getCurrentRequest());
            self::assertSame($parent, $stack->getParentRequest());

            throw $failure;
        });
        $dispatcher->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse($stream));
        $response = $kernel->handle($request, HttpKernel::SUB_REQUEST);
        self::assertSame($stream, $response);
        self::assertSame(410, $response->getStatusCode());
        self::assertSame($parent, $stack->getCurrentRequest());
        try {
            $response->sendContent();
            self::fail('Expected the stream callback to throw.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame($parent, $stack->pop());
        self::assertNull($stack->getCurrentRequest());
    }

    public function testAResponseListenerCanReplaceTheMappedErrorResponse()
    {
        $kernel = new HttpKernel($dispatcher = new EventDispatcher(), new ControllerResolver());
        $controller = static fn () => throw new HttpException(418, headers: ['X-Problem' => 'coffee']);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new JsonResponse()));
        $replacement = new Response('unavailable', 503);
        $dispatcher->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use ($replacement) {
            self::assertSame(418, $event->getResponse()->getStatusCode());
            self::assertSame('coffee', $event->getResponse()->headers->get('X-Problem'));
            $event->setResponse($replacement);
        });
        self::assertSame($replacement, $kernel->handle(new Request(attributes: ['_controller' => $controller])));
        self::assertSame(503, $replacement->getStatusCode());
    }
}
