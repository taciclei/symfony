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

final class RequestStackPreloadTest extends TestCase
{
    public function testFirstClassAndReflectedCallablesKeepTheirOwnReceiver()
    {
        $main = new Request();
        $child = new Request();
        $other = new Request();
        $stack = new class([$main, $child]) extends RequestStack {
            public array $requests = [];
        };
        $stack->requests = [$other];
        $copy = clone $stack;
        $first = $stack->getMainRequest(...);
        $current = $copy->getCurrentRequest(...);
        $parent = (new ReflectionMethod(RequestStack::class, 'getParentRequest'))->getClosure($copy);
        $pop = (new ReflectionMethod(RequestStack::class, 'pop'))->getClosure($stack);

        self::assertSame($child, $pop('extra'));
        $stack->push($other);
        self::assertSame($main, $first());
        self::assertSame($child, $current());
        self::assertSame($main, $parent());
        self::assertSame($other, $pop());
        self::assertSame([$other], $stack->requests);
        self::assertSame($child, $copy->pop());
        self::assertNull($parent());
        self::assertSame($main, $current());
    }

    public function testParentCallsKeepTheDeclaringScopeAcrossOverrides()
    {
        $first = new Request();
        $second = new Request();
        $stack = new class([$first, $second]) extends RequestStack {
            private array $requests = [];

            public function getMainRequest(): ?Request
            {
                return parent::getCurrentRequest();
            }

            public function getCurrentRequest(): ?Request
            {
                return parent::getMainRequest();
            }

            public function pop(): ?Request
            {
                $this->requests[] = parent::pop();

                return parent::getCurrentRequest();
            }
        };
        self::assertSame($second, $stack->getMainRequest());
        self::assertSame($first, $stack->getCurrentRequest());
        self::assertSame($first, $stack->pop());
        self::assertSame($first, $stack->getMainRequest());
        self::assertNull($stack->pop());
        self::assertNull($stack->getCurrentRequest());
    }

    public function testSuspendedMissingKeyWarningCanResumeAfterANestedRemoval()
    {
        $sparse = new RequestStack();
        $child = new Request();
        $next = new Request();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        $property->setValue($sparse, [5 => $child]);
        $read = new Fiber($sparse->getMainRequest(...));
        set_error_handler(static function (int $level, string $message) {
            Fiber::suspend([$level, $message]);

            return true;
        });
        try {
            self::assertSame([\E_WARNING, 'Undefined array key 0'], $read->start());
            self::assertSame($child, $sparse->pop());
            $property->setValue($sparse, [$next]);
            $read->resume();
            self::assertNull($read->getReturn());
            self::assertSame($next, $sparse->getMainRequest());
        } finally {
            restore_error_handler();
        }
    }

    public function testAliasedParentArraySurvivesAThrowingRemoval()
    {
        $first = new Request();
        $other = new Request();
        $tail = new stdClass();
        $values = [&$first, &$tail];
        $stack = new class extends RequestStack {
            public array $requests = [];
        };
        Closure::bind(static function () use ($stack, &$values) {
            $stack->requests = &$values;
        }, null, RequestStack::class)();
        $pop = $stack->pop(...);
        try {
            $pop();
            self::fail('An invalid entry must fail the public return type.');
        } catch (TypeError $error) {
            self::assertStringContainsString('RequestStack::pop()', $error->getMessage());
        }
        self::assertSame([$first], $values);
        $first = $other;
        self::assertSame($other, $stack->getCurrentRequest());
        self::assertSame($other, $pop());
        self::assertSame([], $values);
        self::assertSame([], $stack->requests);
    }

    public function testReleasedCallableLeavesNoReceiverInTheNextLookup()
    {
        $first = new Request();
        $stack = new RequestStack([$first]);
        $read = $stack->getCurrentRequest(...);
        $owner = WeakReference::create($stack);
        $entry = WeakReference::create($first);
        self::assertSame($first, $read());
        unset($read, $first, $stack);
        self::assertNull($owner->get());
        self::assertNull($entry->get());

        $next = new Request();
        $replacement = new RequestStack([$next]);
        self::assertSame($next, $replacement->pop());
        self::assertNull($replacement->getCurrentRequest());
    }
}
