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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsMetadata;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

final class KernelEventSelectionTest extends TestCase
{
    public function testListenersCanBeInstalledAtEachBoundary()
    {
        $stack = new RequestStack();
        $dispatcher = new EventDispatcher();
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $stack);
        $request = new Request();
        $trace = [];
        $early = new Response('early');
        $replacement = new Response('replacement');

        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use (&$trace, $dispatcher, $early, $replacement, $stack) {
            $trace[] = 'request';
            $event->setResponse($early);
            $dispatcher->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use (&$trace, $dispatcher, $early, $replacement, $stack) {
                $trace[] = 'response';
                self::assertSame($early, $event->getResponse());
                self::assertNull($event->controllerMetadata);
                $event->setResponse($replacement);
                $dispatcher->addListener(KernelEvents::FINISH_REQUEST, static function (FinishRequestEvent $event) use (&$trace, $dispatcher, $stack, $replacement) {
                    $trace[] = 'finish';
                    self::assertSame($event->getRequest(), $stack->getCurrentRequest());
                    $dispatcher->addListener(KernelEvents::TERMINATE, static function (TerminateEvent $event) use (&$trace, $stack, $replacement) {
                        $trace[] = 'terminate';
                        self::assertNull($stack->getCurrentRequest());
                        self::assertSame($replacement, $event->getResponse());
                    });
                });
            });
        });

        $response = $kernel->handle($request);
        self::assertSame($replacement, $response);
        $kernel->terminate($request, $response);
        self::assertSame(['request', 'response', 'finish', 'terminate'], $trace);
    }

    public function testControllerCanAddAndRemoveAResponseListenerAfterWarmup()
    {
        $dispatcher = new EventDispatcher();
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $original = new Response();
        $replacement = new Response();
        $listener = static function (ResponseEvent $event) use ($replacement) {
            self::assertInstanceOf(ControllerArgumentsMetadata::class, $event->controllerMetadata);
            self::assertSame(['item'], $event->controllerMetadata->getArguments());
            $event->setResponse($replacement);
        };
        $iteration = 0;
        $request = new Request(attributes: [
            'id' => 'item',
            '_controller' => static function (string $id) use (&$iteration, $dispatcher, $listener, $original) {
                if (2 === ++$iteration) {
                    $dispatcher->addListener(KernelEvents::RESPONSE, $listener);
                } elseif (4 === $iteration) {
                    $dispatcher->removeListener(KernelEvents::RESPONSE, $listener);
                }

                return $original;
            },
        ]);

        foreach ([$original, $replacement, $replacement, $original] as $expected) {
            self::assertSame($expected, $kernel->handle($request));
        }
    }

    public function testLazyFinishListenerSeesNestedStackAndMetadata()
    {
        $stack = new RequestStack();
        $dispatcher = new EventDispatcher();
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $stack);
        $inner = new Request(attributes: ['_controller' => static fn () => new Response('inside')]);
        $outer = new Request(attributes: ['_controller' => static fn () => $kernel->handle($inner, HttpKernel::SUB_REQUEST)]);
        $order = [];
        $dispatcher->addListener(KernelEvents::FINISH_REQUEST, [static function () use (&$order, $stack) {
            $order[] = 'factory';

            return static function (FinishRequestEvent $event) use (&$order, $stack) {
                self::assertSame($event->getRequest(), $stack->getCurrentRequest());
                self::assertInstanceOf(ControllerArgumentsMetadata::class, $event->controllerMetadata);
                $order[] = [$event->getRequest(), $stack->getParentRequest()];
            };
        }]);

        self::assertSame('inside', $kernel->handle($outer)->getContent());
        self::assertSame(['factory', [$inner, $outer], [$outer, null]], $order);
        self::assertNull($stack->getCurrentRequest());
    }

    public function testCustomDispatcherReceivesEveryEventWithoutProbingHasListeners()
    {
        $dispatcher = new class extends EventDispatcher {
            public array $events = [];

            public function hasListeners(?string $eventName = null): bool
            {
                throw new LogicException('Unexpected listener introspection.');
            }

            public function dispatch(object $event, ?string $eventName = null): object
            {
                $this->events[] = $eventName;

                return $event;
            }
        };
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = new Request(attributes: ['_controller' => static fn () => new Response()]);
        $kernel->terminate($request, $kernel->handle($request));

        self::assertSame([KernelEvents::REQUEST, KernelEvents::CONTROLLER, KernelEvents::CONTROLLER_ARGUMENTS, KernelEvents::RESPONSE, KernelEvents::FINISH_REQUEST, KernelEvents::TERMINATE], $dispatcher->events);
    }

    public function testFailureCanRegisterFinishListenerBeforeRethrow()
    {
        $dispatcher = new EventDispatcher();
        $stack = new RequestStack();
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $stack);
        $failure = new LogicException();
        $finished = [];
        $dispatcher->addListener(KernelEvents::REQUEST, static function () use ($failure, &$finished, $dispatcher) {
            $dispatcher->addListener(KernelEvents::FINISH_REQUEST, static function (FinishRequestEvent $event) use (&$finished) {
                $finished[] = $event->getRequest();
            });

            throw $failure;
        });

        $request = new Request();
        try {
            $kernel->handle($request, catch: false);
            self::fail('Expected the original exception.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame([$request], $finished);
        self::assertNull($stack->getCurrentRequest());
    }

    public function testTerminationFlagSurvivesReentryAndIsRestored()
    {
        $dispatcher = new EventDispatcher();
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = new Request(attributes: ['_controller' => static fn () => throw new LogicException()]);
        $states = [];
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$states) {
            $states[] = $event->isKernelTerminating();
            $event->setResponse(new Response('', 500));
        });
        $dispatcher->addListener(KernelEvents::TERMINATE, static function () use ($kernel, $request) {
            $kernel->handle($request);
        });

        $kernel->terminate($request, new Response());
        $kernel->handle($request);
        self::assertSame([true, false], $states);
    }

    public function testArgumentResolverCanChangeTheRetainedController()
    {
        $dispatcher = new EventDispatcher();
        $resolver = new class implements ArgumentResolverInterface {
            public ControllerEvent $event;

            public function getArguments(Request $request, callable $controller, ?ReflectionFunctionAbstract $reflector = null): array
            {
                $this->event->setController(static fn (string $id) => new Response('changed '.$id));

                return ['42'];
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, static function (ControllerEvent $event) use ($resolver) {
            $resolver->event = $event;
        });
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), argumentResolver: $resolver);
        $request = new Request(attributes: ['_controller' => static fn () => new Response('initial')]);

        self::assertSame('changed 42', $kernel->handle($request)->getContent());
    }

    public function testControllerListenerCanRegisterArgumentListener()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER, static function () use ($dispatcher) {
            $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static function (ControllerArgumentsEvent $event) {
                $event->setArguments(['replaced']);
                $event->setController(static fn (string $id) => new Response('item '.$id));
            });
        });
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = new Request(attributes: ['_controller' => static fn () => new Response('initial')]);

        self::assertSame('item replaced', $kernel->handle($request)->getContent());
    }

    public function testScalarHeaderReplacementKeepsOffsetsAndCacheParsing()
    {
        $bag = new HeaderBag();
        $bag->set('X_PHP_OB_Level', '0');
        $bag->set('x-php-ob-level', '1');
        $bag->set('X-PHP-OB-LEVEL', '2', false);
        $bag->set("X_\0\xFF", null);
        $bag->set('42', 'value');
        self::assertSame(['x-php-ob-level' => ['1', '2'], "x-\0\xFF" => [null], 42 => ['value']], $bag->all());
        $bag->set('Cache_Control', 'max-age=42');
        self::assertSame('42', $bag->getCacheControlDirective('max-age'));
        $bag->set('cache-control', 'private');
        self::assertFalse($bag->hasCacheControlDirective('max-age'));
        self::assertTrue($bag->hasCacheControlDirective('private'));
    }
}
