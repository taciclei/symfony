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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SessionDispatchTest extends TestCase
{
    public function testMissingSessionDependsOnTheCallingMethod()
    {
        $request = new Request();
        $stack = new RequestStack();
        foreach ([$stack, $request, $stack] as $i => $reader) {
            if (1 === $i) {
                $stack->push($request);
            }
            try {
                $reader->getSession();
                self::fail('Expected a missing session.');
            } catch (SessionNotFoundException $e) {
                self::assertSame($reader === $request ? 'Session has not been set.' : 'There is currently no session available.', $e->getMessage());
            }
        }
    }

    public function testCookieBagRemainsLazyUntilASessionExists()
    {
        $session = new Session(new MockArraySessionStorage());
        $trace = [];
        $bag = (new ReflectionClass(InputBag::class))->newLazyGhost(static function (InputBag $bag) use (&$trace, $session) {
            $trace[] = 'cookies';
            $bag->__construct([$session->getName() => null]);
        });
        $request = new Request();
        (new ReflectionProperty(Request::class, 'cookies'))->setRawValue($request, $bag);
        self::assertFalse($request->hasPreviousSession());
        self::assertSame([], $trace);
        $request->setSessionFactory(static function () use (&$trace, $session) {
            $trace[] = 'factory';

            return $session;
        });

        self::assertTrue($request->hasPreviousSession());
        self::assertTrue($request->hasPreviousSession());
        self::assertSame(['cookies', 'factory'], $trace);
    }

    public function testLiveCookieTableDefersTheFactoryAcrossEmptyReads()
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $calls = 0;
        $request->setSessionFactory(static function () use (&$calls, $session) {
            ++$calls;

            return $session;
        });
        self::assertFalse($request->hasPreviousSession());
        self::assertFalse($request->hasSession(true));
        self::assertSame(0, $calls);
        $request->cookies->set($session->getName(), null);
        self::assertTrue($request->hasPreviousSession());
        $request->cookies->remove($session->getName());
        self::assertFalse($request->hasPreviousSession());
        $request->cookies->set('other', 'id');
        self::assertFalse($request->hasPreviousSession());
        self::assertSame(1, $calls);
    }

    public function testSessionNameCanReplaceTheCookieReceiver()
    {
        $request = new Request(cookies: ['sid' => null]);
        $session = new class($request) extends Session {
            public function __construct(private Request $request)
            {
                parent::__construct(new MockArraySessionStorage());
            }

            public function getName(): string
            {
                $this->request->initialize(cookies: ['other' => 'id']);

                return 'sid';
            }
        };
        $request->setSessionFactory(static fn () => $session);
        self::assertTrue($request->hasPreviousSession());
        self::assertFalse($request->hasPreviousSession());
        self::assertTrue($request->cookies->has('other'));
    }

    public function testNestedResolutionKeepsTheReceiverAliveUntilTheSetterReturns()
    {
        $outer = new Session(new MockArraySessionStorage());
        $inner = new Session(new MockArraySessionStorage());
        $main = new Request();
        $main->setSession($inner);
        $child = new Request();
        $weak = WeakReference::create($child);
        $stack = new RequestStack([$main, $child]);
        $child->setSessionFactory(static function () use ($stack, $weak, $outer, $inner) {
            $stack->pop();
            self::assertNotNull($weak->get());
            self::assertSame($inner, $stack->getSession());

            return $outer;
        });
        unset($child);

        self::assertSame($outer, $stack->getSession());
        self::assertNull($weak->get());
        self::assertSame($inner, $stack->getSession());
    }

    public function testFactoryCanInstallADifferentFactoryAndThrow()
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $stack = new RequestStack([$request]);
        $error = new RuntimeException('Session initialization failed.');
        $request->setSessionFactory(static function () use ($request, $session, $error) {
            $request->setSessionFactory(static fn () => $session);
            throw $error;
        });

        try {
            $stack->getSession();
            self::fail('Expected the factory exception.');
        } catch (RuntimeException $e) {
            self::assertSame($error, $e);
        }
        self::assertFalse($request->hasSession(true));
        self::assertSame($session, $stack->getSession());
        self::assertSame($session, $request->getSession());
    }

    public function testFactoryReferenceIsCopiedBeforeTheSlotChanges()
    {
        $request = new Request();
        $slot = $session = new Session(new MockArraySessionStorage());
        $request->setSessionFactory(static function &() use (&$slot) {
            return $slot;
        });
        $stack = new RequestStack([$request]);
        self::assertSame($session, $stack->getSession());
        $slot = new Session(new MockArraySessionStorage());
        self::assertSame($session, $request->getSession());
        self::assertSame($session, $stack->getSession());
    }

    public function testInvalidFactoryResultStillReachesTheTypedSetter()
    {
        $request = new Request();
        $request->setSessionFactory(static fn () => false);
        try {
            (new RequestStack([$request]))->getSession();
            self::fail('Expected the setter type check.');
        } catch (TypeError $e) {
            self::assertStringContainsString('Request::setSession()', $e->getMessage());
        }
        self::assertFalse($request->hasSession(true));
    }

    public function testLazyStackIsInitializedOnceAfterAnOrdinaryStack()
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        self::assertSame($session, (new RequestStack([$request]))->getSession());

        $calls = 0;
        $stack = (new ReflectionClass(RequestStack::class))->newLazyGhost(static function (RequestStack $stack) use (&$calls, $request) {
            ++$calls;
            $stack->__construct([$request]);
        });
        self::assertSame(0, $calls);
        self::assertSame($session, $stack->getSession());
        self::assertSame($request, $stack->pop());
        self::assertNull($stack->pop());
        self::assertSame(1, $calls);
    }

    public function testSparseStackUsesCountMinusOneAndDereferencesTheReceiver()
    {
        $session = new Session(new MockArraySessionStorage());
        $child = new Request();
        $child->setSessionFactory(static fn () => $session);
        $stack = new RequestStack();
        (new ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [1 => &$child, 8 => new Request()]);

        self::assertSame($session, $stack->getSession());
        self::assertTrue($child->hasSession(true));
        $child = new Request();
        $this->expectException(SessionNotFoundException::class);
        $stack->getSession();
    }

    public function testVirtualAccessCanReplaceTheStackDuringPresenceCheck()
    {
        $stack = new RequestStack();
        $request = new class($stack) extends Request {
            public array $trace = [];

            public function __construct(private RequestStack $stack)
            {
                parent::__construct();
            }

            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                $this->trace[] = 'has';
                $this->stack->pop();

                return true;
            }

            public function getSession(): SessionInterface
            {
                $this->trace[] = 'get';

                return parent::getSession();
            }
        };
        $session = new Session(new MockArraySessionStorage());
        $request->setSessionFactory(static fn () => $session);
        $stack->push($request);
        self::assertSame($session, $stack->getSession());
        self::assertSame(['has', 'get'], $request->trace);
        self::assertNull($stack->getCurrentRequest());
    }
}
