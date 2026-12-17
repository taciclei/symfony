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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SessionAccessTest extends TestCase
{
    public function testSessionChangesRemainVisibleThroughReferences()
    {
        $request = new Request();
        $stack = new RequestStack([$request]);
        $slot = null;
        Closure::bind(static function (Request $request) use (&$slot) {
            $request->session = &$slot;
        }, null, Request::class)($request);

        self::assertFalse($request->hasSession());
        $created = new Session(new MockArraySessionStorage());
        $slot = static fn () => $created;
        self::assertTrue($request->hasSession());
        self::assertFalse($request->hasSession(true));
        self::assertSame($created, $stack->getSession());
        self::assertSame($created, $slot);
        self::assertTrue($request->hasSession(true));

        $slot = new Session(new MockArraySessionStorage());
        self::assertSame($slot, $request->getSession());
        self::assertSame($slot, $stack->getSession());
        $slot = null;
        self::assertFalse($request->hasSession(true));
        $this->expectException(SessionNotFoundException::class);
        $stack->getSession();
    }

    public function testSessionFactoryCanReplaceTheStackDuringResolution()
    {
        $first = new Request();
        $second = new Request();
        $firstSession = new Session(new MockArraySessionStorage());
        $second->setSession($secondSession = new Session(new MockArraySessionStorage()));
        $stack = new RequestStack([$first]);
        $first->setSessionFactory(static function () use ($stack, $second, $firstSession) {
            $stack->pop();
            $stack->push($second);

            return $firstSession;
        });

        self::assertSame($firstSession, $stack->getSession());
        self::assertSame($firstSession, $first->getSession());
        self::assertSame($secondSession, $stack->getSession());
        self::assertSame($second, $stack->getCurrentRequest());
    }

    public function testAnInitializedClassDoesNotBypassLazyObjectsOfThatClass()
    {
        $session = new Session(new MockArraySessionStorage());
        $warm = new Request();
        $warm->setSession($session);
        self::assertSame($session, $warm->getSession());

        $calls = 0;
        $lazy = (new ReflectionClass(Request::class))->newLazyGhost(static function (Request $request) use (&$calls, $session) {
            ++$calls;
            $request->__construct();
            $request->setSession($session);
        });
        $stack = new RequestStack([$lazy]);
        self::assertSame(0, $calls);
        self::assertSame($session, $stack->getSession());
        self::assertTrue($lazy->hasSession(true));
        self::assertSame(1, $calls);
    }

    public function testPreviousSessionLooksUpTheBagSelectedBeforeCallingTheFactory()
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request(cookies: [$session->getName() => null]);
        $calls = 0;
        $request->setSessionFactory(static function () use ($request, $session, &$calls) {
            ++$calls;
            $request->cookies = new InputBag(['other' => 1]);

            return $session;
        });

        self::assertTrue($request->hasPreviousSession());
        self::assertFalse($request->hasPreviousSession());
        self::assertSame(1, $calls);
    }

    public function testStackKeySelectionAndRelease()
    {
        $first = new Request();
        $first->setSession(new Session(new MockArraySessionStorage()));
        $last = new Request();
        $last->setSession($session = new Session(new MockArraySessionStorage()));
        $stack = new RequestStack();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        $property->setValue($stack, [1 => &$last, 9 => $first]);
        self::assertSame($session, $stack->getSession());
        $last = $first;
        self::assertSame($first->getSession(), $stack->getSession());
        $weak = WeakReference::create($session);
        unset($session);
        self::assertNull($weak->get());

        $property->setValue($stack, [2 => $first]);
        $this->expectException(SessionNotFoundException::class);
        $stack->getSession();
    }

    public function testPresenceUsesPhpArrayKeysAndIncludesNullValues()
    {
        foreach ([ParameterBag::class, InputBag::class] as $class) {
            $bag = new $class([0 => null, -1 => 'negative', "key\0\xff" => null]);
            self::assertTrue($bag->has('0'));
            self::assertTrue($bag->has('-1'));
            self::assertTrue($bag->has("key\0\xff"));
            self::assertFalse($bag->has('00'));
            self::assertFalse($bag->has('key'));
        }
    }
}
