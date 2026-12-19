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
use Symfony\Component\Routing\Route;

final class RouteRulesTest extends TestCase
{
    #[DataProvider('rules')]
    public function testArrayMapKeysAndState(string|array $values)
    {
        $route = new Route('/before');
        foreach (['strtoupper' => 'Methods', 'strtolower' => 'Schemes'] as $callback => $name) {
            $setter = 'set'.$name;
            $getter = 'get'.$name;
            $expected = array_map($callback, (array) $values);
            $route->compile();
            self::assertSame($route, $route->$setter($values));
            self::assertNull($route->__serialize()['compiled']);
            $actual = $route->$getter();
            self::assertSame($expected, $actual);
            self::assertSame(key($expected), key($actual));
            $expected[] = $actual[] = 'next';
            self::assertSame($expected, $actual);
            self::assertNotSame($actual, $route->$getter());
        }
    }

    public static function rules(): iterable
    {
        yield 'one' => ['a'];
        yield 'empty string' => [''];
        yield 'string' => ['htTpS'];
        yield 'empty list' => [[]];
        yield 'packed' => [['GET', 'Post', 'post']];
        yield 'named and numeric' => [['abc' => 'gEt', 21 => 'delete', -2 => 'Patch', '00' => 'x']];
        yield 'negative key' => [[-6 => 'OPTIONS']];
        yield 'non-ASCII' => [["\0\xff" => "\x80aZ\0", '0' => 'ßµ']];
        yield 'numeric values' => [[0, 7, 42, true, false]];
        yield 'short and long tokens' => [[str_repeat('aB', 16), str_repeat('aB', 17), str_repeat('aB', 128), str_repeat('aB', 129)]];
        $empty = [22 => 'GET'];
        unset($empty[22]);
        yield 'empty after removal' => [$empty];
        $sparse = [2 => 'GET', 8 => 'POST', 27 => 'PUT'];
        unset($sparse[27]);
        next($sparse);
        yield 'nonempty after removal' => [$sparse];
        $list = ['get', 'put', 'patch'];
        unset($list[1]);
        yield 'hole' => [$list];
    }

    public function testSingleBytesAreNeverChangedInPlace()
    {
        $route = new Route('/');
        for ($i = 0; $i <= 255; ++$i) {
            $value = chr($i);
            $upper = strtoupper($value);
            $lower = strtolower($value);
            self::assertSame([$upper], $route->setMethods($value)->getMethods());
            self::assertSame([$lower], $route->setSchemes($value)->getSchemes());
            self::assertSame($i, ord($value));
            self::assertSame($i, ord(chr($i)));
        }
    }

    public function testMapSeparatesReferences()
    {
        $token = 'pOsT';
        $values = [&$token];
        $route = new Route('/');
        $route->setMethods($values)->setSchemes($values);
        $token = 'PATCH';
        self::assertSame(['POST'], $route->getMethods());
        self::assertSame(['post'], $route->getSchemes());
        self::assertNull(ReflectionReference::fromArrayElement($route->getMethods(), 0));
        self::assertNull(ReflectionReference::fromArrayElement($route->getSchemes(), 0));
    }

    public function testReentrantConversionAndFailure()
    {
        $route = new Route('/', methods: 'get');
        $item = new class($route) implements Stringable {
            public int $calls = 0;

            public function __construct(private Route $route)
            {
            }

            public function __toString(): string
            {
                ++$this->calls;
                $this->route->setSchemes('HTTPS');

                throw new LogicException('failed');
            }
        };
        $route->compile();

        try {
            $route->setMethods(['put', $item, 'post']);
            self::fail('Expected string conversion to throw.');
        } catch (LogicException $e) {
            self::assertSame('failed', $e->getMessage());
        }

        self::assertSame(1, $item->calls);
        self::assertSame(['GET'], $route->getMethods());
        self::assertSame(['https'], $route->getSchemes());
        self::assertNull($route->__serialize()['compiled']);
    }
}
