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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

final class KernelControllerLifetimeTest extends TestCase
{
    public function testReplacingTheLastControllerReferenceCanChangeArguments()
    {
        $resolver = new class implements ControllerResolverInterface {
            public function getController(Request $request): callable|false
            {
                return new class($request) {
                    public function __construct(private Request $request)
                    {
                    }

                    public function __invoke(): Response
                    {
                        throw new LogicException('Expected the replacement controller.');
                    }

                    public function __destruct()
                    {
                        $this->request->attributes->get('arguments')?->setArguments(['after']);
                    }
                };
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static function (ControllerArgumentsEvent $event) {
            $event->getRequest()->attributes->set('arguments', $event);
            $event->setArguments(['before']);
            $event->setController(static fn (string $value) => new Response($value));
        });

        $kernel = new HttpKernel($dispatcher, $resolver);
        self::assertSame('after', $kernel->handle(new Request())->getContent());
    }
}
