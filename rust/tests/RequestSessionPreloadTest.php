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
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class RequestSessionPreloadTest extends TestCase
{
    public function testCallablesUseTheLiveReceiverAndNormalizedPresenceFlag()
    {
        $ready = new Session(new MockArraySessionStorage());
        $first = new class extends Request {};
        $second = clone $first;
        $first->setSessionFactory(static fn () => $ready);
        $second->setSession($other = new Session(new MockArraySessionStorage()));
        $present = $first->hasSession(...);
        $read = (new ReflectionMethod(Request::class, 'getSession'))->getClosure($first);
        $secondRead = $second->getSession(...);
        $argument = '0';
        self::assertTrue($present(skipIfUninitialized: $argument));
        self::assertSame('0', $argument);
        $argument = 1;
        self::assertFalse(call_user_func_array($present, [&$argument, 'extra']));
        self::assertSame(1, $argument);
        self::assertSame($other, $secondRead());
        self::assertFalse($present(true));
        self::assertSame($ready, $read('extra'));
        self::assertTrue($present(true));
        $first->setSession($other);
        self::assertSame($other, $read());
    }

    public function testSuspendedFactoryRetainsTheSelectedRequestUntilPublication()
    {
        $session = new Session(new MockArraySessionStorage());
        $next = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSessionFactory(static fn () => Fiber::suspend('waiting'));
        $stack = new RequestStack([$request]);
        $owner = WeakReference::create($request);
        $read = new Fiber($stack->getSession(...));
        unset($request);

        self::assertSame('waiting', $read->start());
        $stack->pop();
        self::assertNotNull($owner->get());
        $replacement = new Request();
        $replacement->setSession($next);
        $stack->push($replacement);
        self::assertSame($next, $stack->getSession());
        $read->resume($session);
        self::assertSame($session, $read->getReturn());
        self::assertSame($next, $stack->getSession());
        self::assertNull($owner->get());
    }

    public function testMissingSessionKeepsThePreviousExceptionAndUsesFreshObjects()
    {
        $request = new Request();
        $default = (new SessionNotFoundException())->getMessage();
        $last = null;
        foreach ([$request, new RequestStack([$request]), new RequestStack(), $request] as $source) {
            $cause = new LogicException('Previous exception.');
            try {
                try {
                    throw $cause;
                } finally {
                    $source->getSession();
                }
            } catch (SessionNotFoundException $error) {
                self::assertSame($cause, $error->getPrevious());
                self::assertNotSame($last, $error);
                self::assertSame($source === $request ? 'Session has not been set.' : $default, $error->getMessage());
                $last = $error;
            }
        }
        self::assertFalse($request->hasSession());
    }

    public function testInheritedFactoryKeepsVirtualSetterAndReturnValue()
    {
        $request = new class extends Request {
            public array $seen = [];

            public function setSession(SessionInterface $session): void
            {
                $this->seen[] = $session;
                parent::setSession(new Session(new MockArraySessionStorage()));
            }
        };
        $expected = new Session(new MockArraySessionStorage());
        $request->setSessionFactory(static fn () => $expected);
        $stack = new RequestStack([$request]);

        self::assertSame($expected, $stack->getSession());
        self::assertSame([$expected], $request->seen);
        self::assertNotSame($expected, $stack->getSession());
        self::assertSame($request->getSession(), $stack->getSession());
    }
}
