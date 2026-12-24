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

final class RequestSessionMethodsTest extends TestCase
{
    public function testNamedFlagAndWeakCallsPreserveCallerReferences()
    {
        $request = new Request();
        $request->setSessionFactory(static fn () => throw new LogicException('A presence check ran the factory.'));
        $method = new ReflectionMethod($request, 'hasSession');
        $flag = '0';
        $arguments = ['skipIfUninitialized' => &$flag];
        self::assertTrue($method->invokeArgs($request, $arguments));
        self::assertSame('0', $flag);
        $flag = 42;
        self::assertFalse($method->invokeArgs($request, $arguments));
        self::assertSame(42, $flag);
        self::assertTrue($request->hasSession(false, 'extra'));
        self::assertFalse($request->hasSession(skipIfUninitialized: true));
        self::assertTrue($request->hasSession());
    }

    public function testParentReadsDoNotChangeVirtualStackDispatch()
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new class extends Request {
            public array $events = [];

            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                $this->events[] = 'has';

                return parent::hasSession($skipIfUninitialized);
            }

            public function getSession(): SessionInterface
            {
                $this->events[] = 'get';

                return parent::getSession();
            }

            private function readSessionScoped(): never
            {
                throw new LogicException('A parent read reached the private method of its child.');
            }
        };
        $request->setSession($session);
        self::assertSame($session, $request->getSession());
        self::assertTrue($request->hasSession());
        $request->events = [];
        self::assertSame($session, (new RequestStack([$request]))->getSession());
        self::assertSame(['has', 'get'], $request->events);
        $request->initialize();
        self::assertSame($session, $request->getSession());
        $class = $request::class;
        $request = new $class();
        try {
            $request->getSession();
            self::fail('A new request must have no session.');
        } catch (SessionNotFoundException $e) {
            self::assertSame('Session has not been set.', $e->getMessage());
        }
    }

    public function testAReferenceTracksFactoryReplacementAndRelease()
    {
        $request = new class extends Request {
            public function bind(mixed &$value): void
            {
                $this->session = &$value;
            }
        };
        $slot = null;
        $request->bind($slot);
        self::assertFalse($request->hasSession());
        $slot = static fn () => new Session(new MockArraySessionStorage());
        $factory = WeakReference::create($slot);
        self::assertTrue($request->hasSession());
        self::assertFalse($request->hasSession(true));
        $session = $request->getSession('extra');
        self::assertNull($factory->get());
        self::assertSame($session, $slot);
        self::assertTrue($request->hasSession(true));
        $slot = null;
        self::assertFalse($request->hasSession());
        $reference = WeakReference::create($session);
        unset($session);
        self::assertNull($reference->get());
    }

    public function testHooksStillObserveBothReadsAfterAPlainRequest()
    {
        $session = new Session(new MockArraySessionStorage());
        $plain = new Request();
        $plain->setSession($session);
        self::assertSame($session, $plain->getSession());
        $request = new class($session) extends Request {
            public int $reads = 0;

            protected SessionInterface|Closure|null $session {
                get {
                    return match (++$this->reads) {
                        1, 3 => $this->value,
                        2 => static fn () => throw new LogicException('The factory must stay lazy.'),
                        default => null,
                    };
                }
            }

            public function __construct(private SessionInterface $value)
            {
            }
        };
        self::assertFalse($request->hasSession(true));
        self::assertSame(2, $request->reads);
        self::assertSame($session, $request->getSession());
        self::assertFalse($request->hasSession(true));
        self::assertSame(4, $request->reads);
    }

    public function testReturnedReferenceIsCapturedBeforeTheFactoryIsReleased()
    {
        $request = new Request();
        $value = $first = new Session(new MockArraySessionStorage());
        $second = new Session(new MockArraySessionStorage());
        $request->setSessionFactory(new class($request, $value, $second) {
            public function __construct(private Request $request, private SessionInterface &$value, private SessionInterface $second)
            {
            }

            public function &__invoke(): SessionInterface
            {
                $this->request->setSession($this->second);

                return $this->value;
            }

            public function __destruct()
            {
                $this->value = $this->second;
            }
        });

        self::assertSame($first, $request->getSession());
        self::assertSame($second, $value);
        self::assertSame($first, $request->getSession());
    }

    public function testFactoryMaySuspendAndReplaceTheLiveSlot()
    {
        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $intermediate = new Session(new MockArraySessionStorage());
        $request->setSessionFactory(static function () use ($session) {
            Fiber::suspend('paused');

            return $session;
        });
        $fiber = new Fiber($request->getSession(...));
        self::assertSame('paused', $fiber->start());
        self::assertTrue($request->hasSession());
        self::assertFalse($request->hasSession(true));
        $request->setSession($intermediate);
        self::assertSame($intermediate, $request->getSession());
        $fiber->resume();
        self::assertSame($session, $fiber->getReturn());
        self::assertSame($session, $request->getSession());
        self::assertTrue($request->hasSession(true));
    }
}
