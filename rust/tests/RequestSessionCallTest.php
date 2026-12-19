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

final class RequestSessionCallTest extends TestCase
{
    public function testThePublicReaderAppearsAtTheTopOfTheExceptionTrace()
    {
        $request = new Request();
        $stack = new RequestStack();
        foreach ([$request, $stack, new RequestStack([$request]), $request] as $source) {
            try {
                $source->getSession();
                self::fail('A missing session should throw.');
            } catch (SessionNotFoundException $error) {
                $frame = $error->getTrace()[0];
                self::assertSame($source::class, $frame['class']);
                self::assertSame('getSession', $frame['function']);
            }
        }
    }

    public function testInheritedReadersKeepTheFactoryInThePublicMethod()
    {
        $session = new Session(new MockArraySessionStorage());
        $first = new class extends Request {};
        $second = new class extends Request {};
        $calls = [];
        foreach ([$first, $second, $first] as $request) {
            $request->setSessionFactory(static function &() use (&$session, &$calls) {
                $calls[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $session;
            });
            self::assertTrue($request->hasSession());
            self::assertFalse($request->hasSession(skipIfUninitialized: true));
            self::assertSame($session, $request->getSession());
            self::assertSame($session, $request->getSession());
        }
        self::assertCount(3, $calls);
        foreach ($calls as $trace) {
            self::assertContains('getSession', $trace);
            self::assertNotContains('readSessionScoped', $trace);
        }
    }

    public function testSuspensionKeepsTheOriginalSetter()
    {
        $first = new class extends Request {};
        $other = new class extends Request {
            public int $calls = 0;

            public function setSession(SessionInterface $session): void
            {
                ++$this->calls;
                parent::setSession($session);
            }
        };
        $session = new Session(new MockArraySessionStorage());
        $replacement = new Session(new MockArraySessionStorage());
        $first->setSessionFactory(static fn () => Fiber::suspend('paused'));
        $fiber = new Fiber($first->getSession(...));
        self::assertSame('paused', $fiber->start());
        $other->setSessionFactory(static fn () => $replacement);
        self::assertSame($replacement, $other->getSession());
        self::assertSame(1, $other->calls);
        $fiber->resume($session);
        self::assertSame($session, $fiber->getReturn());
        self::assertSame($session, $first->getSession());
        self::assertSame($replacement, $other->getSession());
        self::assertSame(1, $other->calls);
    }

    public function testRedeclaredPropertyRetainsItsHooksAcrossOtherReaders()
    {
        $plain = new class extends Request {};
        $hooked = new class extends Request {
            public int $reads = 0;
            public int $writes = 0;

            protected SessionInterface|Closure|null $session = null {
                get {
                    ++$this->reads;

                    return $this->session;
                }
                set {
                    ++$this->writes;
                    $this->session = $value;
                }
            }
        };
        $ready = new Session(new MockArraySessionStorage());
        $plain->setSession($ready);
        $hooked->setSessionFactory(static fn () => $ready);
        self::assertSame($ready, $plain->getSession());
        self::assertSame($ready, $hooked->getSession());
        self::assertTrue($plain->hasSession());
        self::assertSame($ready, $hooked->getSession());
        self::assertSame(2, $hooked->reads);
        self::assertSame(2, $hooked->writes);
    }
}
