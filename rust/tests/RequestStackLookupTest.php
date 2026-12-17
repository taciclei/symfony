<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class RequestStackLookupTest extends TestCase
{
    public function testNegativeParentKeyAndHoles(): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        $property->setValue($stack, [-1 => $request]);

        self::assertNull($stack->getCurrentRequest());
        self::assertSame($request, $stack->getParentRequest());

        $requests = [$request, null, new Request(), $request];
        unset($requests[1]);
        $property->setValue($stack, $requests);
        self::assertSame($requests[2], $stack->getCurrentRequest());
        self::assertNull($stack->getParentRequest());

        $property->setValue($stack, [0 => $request, 'other' => new Request()]);
        self::assertNull($stack->getCurrentRequest());
        self::assertSame($request, $stack->getParentRequest());
    }

    public function testReferencedArrayAndEntriesAreReadLiveWithoutMovingThePointer(): void
    {
        $first = new Request();
        $second = new Request();
        $values = [&$first, &$second];
        next($values);
        $stack = new RequestStack();
        Closure::bind(static function () use ($stack, &$values) { $stack->requests = &$values; }, null, RequestStack::class)();
        $saved = $stack->getCurrentRequest();
        self::assertSame($second, $saved);
        self::assertSame($first, $stack->getParentRequest());
        self::assertSame(1, key($values));

        $second = new Request();
        self::assertNotSame($second, $saved);
        self::assertSame($second, $stack->getCurrentRequest());
        $first = null;
        self::assertNull($stack->getParentRequest());
        $values = [$saved];
        self::assertSame($saved, $stack->getCurrentRequest());
        self::assertNull($stack->getParentRequest());
    }

    public function testLazyStackInitializesOnce(): void
    {
        $first = new Request();
        $second = new Request();
        $calls = 0;
        $stack = (new ReflectionClass(RequestStack::class))->newLazyGhost(static function (RequestStack $stack) use ($first, $second, &$calls) {
            ++$calls;
            $stack->push($first);
            $stack->push($second);
        });

        self::assertSame(0, $calls);
        self::assertSame($first, $stack->getParentRequest());
        self::assertSame($second, $stack->getCurrentRequest());
        self::assertSame(1, $calls);
    }

    #[DataProvider('provideLookupMethods')]
    public function testInvalidValuesStillFailAtThePublicReturnType(string $method, array $values): void
    {
        $stack = new RequestStack();
        (new ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, $values);
        try {
            $stack->$method();
            self::fail('An invalid stack entry must fail the declared return type.');
        } catch (TypeError $error) {
            self::assertStringStartsWith(RequestStack::class.'::'.$method.'(): Return value must be of type ?', $error->getMessage());
        }
        $stack->push($valid = new Request());
        self::assertSame($valid, $stack->getCurrentRequest());
    }

    public static function provideLookupMethods(): iterable
    {
        yield 'current' => ['getCurrentRequest', [false]];
        yield 'parent' => ['getParentRequest', ['invalid', null]];
    }
}
