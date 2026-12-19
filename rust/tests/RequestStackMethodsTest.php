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

final class RequestStackMethodsTest extends TestCase
{
    public function testThePublicMethodsKeepTheirDeclaringClassAndReturnType()
    {
        $stack = new class extends RequestStack {};
        foreach (['getCurrentRequest', 'getParentRequest', 'getMainRequest', 'pop'] as $name) {
            $method = new ReflectionMethod($stack, $name);
            self::assertSame(RequestStack::class, $method->getDeclaringClass()->getName());
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame(0, $method->getNumberOfParameters());
            self::assertSame('?'.Request::class, (string) $method->getReturnType());
            self::assertSame(extension_loaded('symfony_rust') && !ini_get('opcache.preload'), $method->isInternal());
            self::assertNull($method->getClosure($stack)('extra'));
        }
    }

    public function testSubclassWithAnotherRequestsPropertyAndVirtualPush()
    {
        $first = new Request();
        $second = new class extends Request {};
        $third = new Request();
        $stack = new class([$first, $second]) extends RequestStack {
            private array $requests = [];

            public function push(Request $request): void
            {
                $this->requests[] = $request;
                parent::push($request);
            }

            public function history(): array
            {
                return $this->requests;
            }

            public function getCurrentRequest(): ?Request
            {
                return parent::getCurrentRequest();
            }
        };
        $snapshot = clone $stack;
        self::assertSame($second, $stack->pop());
        $stack->push($third);
        self::assertSame($third, $stack->getCurrentRequest());
        self::assertSame($first, $stack->getParentRequest());
        self::assertSame($first, $stack->getMainRequest());
        self::assertSame([$first, $second, $third], $stack->history());
        self::assertSame($second, $snapshot->getCurrentRequest());
        self::assertSame([$first, $second], $snapshot->history());
    }

    public function testWrongObjectKeepsThePublicErrorAndPopConsumesItOnce()
    {
        $request = new Request();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        $stack = new class extends RequestStack {};
        foreach (['getMainRequest', 'getParentRequest', 'getCurrentRequest', 'pop'] as $method) {
            $bad = new stdClass();
            $values = match ($method) {
                'getMainRequest', 'getParentRequest' => [$bad, $request],
                default => [$request, $bad],
            };
            $property->setValue($stack, $values);
            try {
                $stack->$method();
                self::fail('An unrelated object must fail the return type.');
            } catch (TypeError $error) {
                self::assertSame(RequestStack::class.'::'.$method.'(): Return value must be of type ?'.Request::class.', stdClass returned', $error->getMessage());
            }
            self::assertSame('pop' === $method ? [$request] : $values, $property->getValue($stack));
        }
    }

    public function testSparseWarningCanReplaceTheStackDuringTheRead()
    {
        $first = new Request();
        $next = new Request();
        $stack = new class extends RequestStack {
            private function readStack(int $offset): mixed
            {
                throw new LogicException('A subclass cannot replace the scoped reader.');
            }
        };
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        $property->setValue($stack, [8 => $first]);
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings, $property, $stack, $next) {
            $warnings[] = [$level, $message];
            $property->setValue($stack, [$next]);

            return true;
        });
        try {
            self::assertNull($stack->getMainRequest());
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Undefined array key 0']], $warnings);
        self::assertSame($next, $stack->getMainRequest());
        self::assertSame($next, $stack->pop());
        self::assertNull($stack->pop());
    }

    public function testLazyProxyKeepsTheInitializedReceiverAndItsLiveReferences()
    {
        $first = new Request();
        $second = new Request();
        $target = new RequestStack();
        $values = [&$first, $second];
        Closure::bind(static function (RequestStack $target) use (&$values) {
            $target->requests = &$values;
        }, null, RequestStack::class)($target);
        $calls = 0;
        $proxy = (new ReflectionClass(RequestStack::class))->newLazyProxy(static function () use ($target, &$calls) {
            ++$calls;

            return $target;
        });
        self::assertSame(0, $calls);
        self::assertSame($first, $proxy->getMainRequest());
        $first = new Request();
        self::assertSame($first, $proxy->getParentRequest());
        self::assertSame($second, $proxy->pop());
        self::assertSame([$first], $values);
        self::assertSame($first, $target->getCurrentRequest());
        self::assertSame($first, $proxy->pop());
        self::assertSame([], $values);
        self::assertSame(1, $calls);
    }

    public function testMixedKeysSurviveSeparationAndOnlyTheNumericTailRewinds()
    {
        $request = new Request();
        $next = new Request();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        foreach ([
            [[0, 1, 8], 8],
            [[0, 1, 'last'], 2],
            [[0, 99, 2], 100],
            [[0, 4, 9], 9],
        ] as [$keys, $expectedKey]) {
            $stack = new RequestStack();
            $values = [$keys[0] => $request, $keys[1] => $request, $keys[2] => &$next];
            $property->setValue($stack, $values);
            $snapshot = clone $stack;
            self::assertSame($next, $stack->pop());
            $stack->push($request);
            self::assertSame([$keys[0], $keys[1], $expectedKey], array_keys($property->getValue($stack)));
            self::assertSame($values, $property->getValue($snapshot));
            $next = new Request();
            self::assertSame($next, $snapshot->pop());
            self::assertSame($request, $stack->pop());
        }
    }

    public function testPopAfterAHashTableCopyCompactsDeletedBuckets()
    {
        $first = new Request();
        $last = new Request();
        $stack = new RequestStack();
        $values = ['main' => $first, 'obsolete' => new Request(), 'sub' => $last];
        unset($values['obsolete']);
        (new ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, $values);
        self::assertSame($last, $stack->pop());
        self::assertSame($first, $stack->pop());
        self::assertNull($stack->pop());
        self::assertSame(['main' => $first, 'sub' => $last], $values);
    }

    public function testWrongObjectIsReleasedAfterTheReturnTypeError()
    {
        $stack = new RequestStack();
        $bad = new stdClass();
        $bad->cycle = $bad;
        $reference = WeakReference::create($bad);
        (new ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [$bad]);
        unset($bad);

        try {
            $stack->pop();
            self::fail('An unrelated object must fail the return type.');
        } catch (TypeError $error) {
            self::assertStringContainsString('RequestStack::pop()', $error->getMessage());
        }
        unset($error);
        gc_collect_cycles();
        self::assertNull($reference->get());
        self::assertNull($stack->pop());
    }
}
