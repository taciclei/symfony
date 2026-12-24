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

final class RoutePathTest extends TestCase
{
    #[DataProvider('patterns')]
    public function testPathAndHostKeepDistinctRules(string $input, string $expected)
    {
        $route = new Route('/before');
        self::assertSame($route, $route->setPath(pattern: $input));
        self::assertSame($expected, $route->getPath());
        self::assertSame($route, $route->setHost(pattern: $input));
        self::assertSame($input, $route->getHost());
        self::assertSame($expected, $route->getPath());
        self::assertSame('', $route->setHost(null)->getHost());
    }

    public static function patterns(): iterable
    {
        yield 'empty' => ['', '/'];
        yield 'slashes' => ['////', '/'];
        yield 'all trim bytes' => [" \t\r\n\0\v", '/'];
        yield 'form feed' => ["\f//x\f", "/\f//x\f"];
        yield 'space after slash' => [' // /x/ ', '/ /x/'];
        yield 'inner bytes' => [" \t///\0a//\xff/\v", "/\0a//\xff/"];
        yield 'numeric' => ['0', '/0'];
        yield 'markers outside variables' => [' //a:b?c<d> ', '/a:b?c<d>'];
        yield 'wide' => [str_repeat('//abc/', 100), '/abc/'.str_repeat('//abc/', 99)];
    }

    public function testEveryBoundaryByte()
    {
        $route = new Route('/');
        for ($i = 0; $i <= 255; ++$i) {
            $byte = chr($i);
            $input = $byte.'//a'.$byte;
            $trim = in_array($i, [0, 9, 10, 11, 13, 32], true);
            $expected = $trim ? '/a' : ('/' === $byte ? '/a/' : '/'.$input);
            self::assertSame($expected, $route->setPath($input)->getPath(), 'path byte '.$i);
            self::assertSame($input, $route->setHost($input)->getHost(), 'host byte '.$i);
        }
    }

    public function testCompiledStateAndClones()
    {
        $route = new Route('/old/{id}');
        $compiled = $route->compile();
        $copy = clone $route;
        $route->setPath(' ///new/{name} ');
        self::assertNull($route->__serialize()['compiled']);
        self::assertSame(['name'], $route->compile()->getVariables());
        self::assertSame($compiled, $copy->compile());
        $route->setHost('{tenant}.example.test');
        self::assertNull($route->__serialize()['compiled']);
        self::assertSame(['tenant', 'name'], $route->compile()->getVariables());
        self::assertSame('/old/{id}', $copy->getPath());
        self::assertSame('', $copy->getHost());
    }

    public function testInlineSettersAndMappingOrder()
    {
        $route = new class('/warm') extends Route {
            public array $calls = [];

            public function setDefault(string $name, mixed $default): static
            {
                $this->calls[] = [$name, $default];

                return parent::setDefault($name, $default);
            }

            public function setRequirement(string $key, string $regex): static
            {
                $this->calls[] = [$key, $regex];

                return parent::setRequirement($key, $regex);
            }
        };
        $route->setPath(' //{!id:item.key<\d+>?1}/{slug?} ');
        $route->setHost('{tenant:shop<[a-z]+>?www}.test');
        self::assertSame('/{!id}/{slug}', $route->getPath());
        self::assertSame('{tenant}.test', $route->getHost());
        self::assertSame([
            ['id', '1'], ['id', '\d+'], ['slug', null],
            ['_route_mapping', ['id' => ['item', 'key']]],
            ['tenant', 'www'], ['tenant', '[a-z]+'],
            ['_route_mapping', ['id' => ['item', 'key'], 'tenant' => 'shop']],
        ], $route->calls);
    }

    public function testThrowingSetterKeepsEarlierWrites()
    {
        $route = new class('/old') extends Route {
            public function setRequirement(string $key, string $regex): static
            {
                $this->setHost('changed.test');

                throw new LogicException($key);
            }
        };
        $route->compile();

        try {
            $route->setPath('/{id<\d+>?2}');
            self::fail('Expected the requirement setter to throw.');
        } catch (LogicException $e) {
            self::assertSame('id', $e->getMessage());
        }

        self::assertSame('/old', $route->getPath());
        self::assertSame('2', $route->getDefault('id'));
        self::assertSame('changed.test', $route->getHost());
        self::assertNull($route->__serialize()['compiled']);
        self::assertSame('/next', $route->setPath('//next')->getPath());
    }
}
