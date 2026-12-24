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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class RequestStackPopTest extends TestCase
{
    public function testNestedRequestsCanReuseTheVacatedPosition()
    {
        $main = new Request();
        $child = new Request();
        $stack = new RequestStack([$main]);
        for ($i = 0; $i < 3; ++$i) {
            $stack->push($child);
            self::assertSame($main, $stack->getParentRequest());
            self::assertSame($child, $stack->pop());
            self::assertSame($main, $stack->getCurrentRequest());
        }
        self::assertSame($main, $stack->pop());
        self::assertNull($stack->pop());
        $stack->push($child);
        self::assertSame($child, $stack->getMainRequest());
    }

    public function testInternalPointerResetsAndAHighNextIndexSurvives()
    {
        $main = new Request();
        $child = new Request();
        $third = new Request();
        $stack = new RequestStack([$main, $child, $third]);
        $position = Closure::bind(static fn () => key($stack->requests), null, RequestStack::class);
        Closure::bind(static function () use ($stack) {
            next($stack->requests);
            $stack->requests[3] = new Request();
            unset($stack->requests[3]);
        }, null, RequestStack::class)();
        self::assertSame(1, $position());
        self::assertSame($third, $stack->pop());
        self::assertSame(0, $position());
        $stack->push($third);
        self::assertNull($stack->getCurrentRequest());
        self::assertSame([0 => $main, 1 => $child, 4 => $third], (new ReflectionProperty(RequestStack::class, 'requests'))->getValue($stack));
        self::assertSame($third, $stack->pop());
    }

    public function testCloneAndSnapshotKeepTheOriginalArray()
    {
        $first = new Request();
        $last = new Request();
        $stack = new RequestStack([$first, $last]);
        $copy = clone $stack;
        $snapshot = (new ReflectionProperty(RequestStack::class, 'requests'))->getValue($stack);
        self::assertSame($last, $copy->pop());
        self::assertSame($first, $copy->getCurrentRequest());
        self::assertSame($last, $stack->getCurrentRequest());
        self::assertSame($last, $stack->pop());
        self::assertSame([$first, $last], $snapshot);
    }

    public function testArrayAndElementReferencesRemainLive()
    {
        $first = new Request();
        $second = new Request();
        $requests = [$first, &$second];
        $stack = new RequestStack();
        Closure::bind(static function () use ($stack, &$requests) { $stack->requests = &$requests; }, null, RequestStack::class)();
        $saved = $second;
        $popped = $stack->pop();
        $second = new Request();
        self::assertSame($saved, $popped);
        self::assertSame([$first], $requests);
        $stack->push($second);
        self::assertSame([$first, $second], $requests);
        self::assertSame($second, $stack->pop());
        self::assertSame([$first], $requests);
    }

    public function testInvalidTailIsRemovedOnlyOnceBeforeTheReturnTypeError()
    {
        $first = new Request();
        $stack = new RequestStack();
        (new ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [$first, false]);
        try {
            $stack->pop();
            self::fail('A false request cannot satisfy the return type.');
        } catch (TypeError $error) {
            self::assertStringStartsWith(RequestStack::class.'::pop(): Return value must be of type ?', $error->getMessage());
        }
        self::assertSame($first, $stack->pop());
        self::assertNull($stack->pop());
    }

    public function testLazyInitializationRunsBeforeTheFirstPop()
    {
        $first = new Request();
        $runs = 0;
        $stack = (new ReflectionClass(RequestStack::class))->newLazyGhost(static function (RequestStack $stack) use (&$runs, $first) {
            ++$runs;
            $stack->push($first);
        });
        self::assertSame(0, $runs);
        self::assertSame($first, $stack->pop());
        self::assertNull($stack->pop());
        self::assertSame(1, $runs);
    }
}
