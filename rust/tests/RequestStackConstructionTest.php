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

final class RequestStackConstructionTest extends TestCase
{
    public function testBulkConstructionDoesNotKeepTheInputKeysCursorOrReferences()
    {
        $first = new Request();
        $second = new Request();
        $saved = $second;
        $inputs = [$first, &$second];
        next($inputs);
        $stack = new RequestStack($inputs);
        $second = new Request();
        self::assertSame($saved, $stack->getCurrentRequest());
        self::assertSame(1, key($inputs));
        self::assertSame(0, key((new ReflectionProperty(RequestStack::class, 'requests'))->getValue($stack)));
        $stack->__construct([7 => $second, 'last' => $first]);
        self::assertSame($first, $stack->pop());
        self::assertSame($second, $stack->pop());
        self::assertSame($saved, $stack->pop());
        self::assertSame($first, $stack->pop());
    }

    public function testBulkConstructionDetachesAtTheFirstWriteOnEitherSide()
    {
        $first = new Request();
        $second = new Request();
        $third = new Request();
        $values = [$first, $second];
        $stack = new RequestStack($values);
        $copy = new RequestStack($values);
        self::assertSame($second, $stack->pop());
        self::assertSame([$first, $second], $values);
        $values[0] = $third;
        $stack->push($third);
        self::assertSame($first, $copy->getMainRequest());
        self::assertSame($second, $copy->getCurrentRequest());
        self::assertSame($third, $stack->getCurrentRequest());
        self::assertSame([$third, $second], $values);
    }

    public function testRepeatedConstructionAppendsAtTheActualNextKey()
    {
        $request = new Request();
        $stack = new RequestStack();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        foreach ([-6, 4] as $previous) {
            $requests = [$previous => $request];
            unset($requests[$previous]);
            $property->setValue($stack, $requests);
            $stack->__construct([$request]);
            self::assertSame([$previous + 1 => $request], $property->getValue($stack));
        }
    }

    public function testThrowingWarningHandlerCanReplaceTheMainRequest()
    {
        $first = new Request();
        $second = new Request();
        $stack = new RequestStack();
        $property = new ReflectionProperty(RequestStack::class, 'requests');
        $property->setValue($stack, [2 => $first]);
        set_error_handler(static function (int $level, string $message) use ($stack, $property, $second): never {
            self::assertSame(\E_WARNING, $level);
            self::assertSame('Undefined array key 0', $message);
            $property->setValue($stack, [$second]);

            throw new RuntimeException('missing main');
        });
        try {
            $stack->getMainRequest();
            self::fail('The warning handler must interrupt the read.');
        } catch (RuntimeException $error) {
            self::assertSame('missing main', $error->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertSame($second, $stack->getMainRequest());
    }
}
