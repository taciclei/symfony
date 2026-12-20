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
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteQueryDefaultsTest extends TestCase
{
    private static function generators(RouteCollection $routes): iterable
    {
        yield new UrlGenerator($routes, new RequestContext());
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), new RequestContext());
    }

    public static function queries(): iterable
    {
        yield 'mixed order' => [['a' => 1, 'b' => 2], ['a' => '1', 'c' => 'other', 'b' => '2', 'd' => false], '?c=other&d=0'];
        yield 'first numeric' => [[0 => 2], [0 => '02', 1 => 'b', 3 => 'c'], '?1=b&3=c'];
        yield 'all removed' => [['a' => 0, 'b' => 10], ['a' => false, 'b' => '1e1'], ''];
        yield 'non-numeric zero' => [['a' => 0], ['a' => 'zero'], '?a=zero'];
        yield 'nested unique' => [[], ['q' => ['a' => null, 'b' => 'a b']], '?q%5Bb%5D=a%20b'];
        yield 'binary key' => [["a\0b" => 1], ["a\0b" => '01', "a\0c" => '2'], '?a%00c=2'];
        yield 'explicit object' => [[], ['q' => 1, '_query' => ['other' => (object) ['a' => 3]]], '?q=1&other%5Ba%5D=3'];
        yield 'mixed object' => [['a' => 1], ['a' => '01', 'q' => [(object) ['x' => 1]]], '?q%5B0%5D%5Bx%5D=1'];
        yield 'disjoint' => [['other' => 1], ['q' => 'hello world'], '?q=hello%20world'];
        yield 'loose numeric' => [['a' => 4], ['a' => '04', 'b' => 1], '?b=1'];
        yield 'loose boolean' => [['a' => true], ['a' => 'yes'], ''];
        yield 'null default' => [['a' => null], ['a' => ''], ''];
        yield 'explicit false' => [['a' => true], ['a' => false], '?a=0'];
        yield 'case' => [['Q' => 'same'], ['q' => 'same'], '?q=same'];
        yield 'null byte' => [["a\0b" => 1], ["a\0c" => '1'], '?a%00c=1'];
        yield 'zero' => [[0 => 'one'], [0 => 'two', '01' => 'first'], '?0=two&01=first'];
        yield 'negative' => [[-1 => 'one'], [-1 => 'one', 5 => 'five'], '?5=five'];
        yield 'empty name' => [['a' => 1], ['' => 'two'], '?=two'];
        yield 'nested' => [['a' => ['x' => 3]], ['a' => ['x' => '3'], 'b' => ['n' => 'q']], '?b%5Bn%5D=q'];
        yield 'explicit query' => [['_query' => ['order' => 'asc', 'limit' => 20]], ['limit' => 10, '_query' => ['order' => 'desc']], '?order=desc&limit=10'];
        yield 'fragment' => [['_fragment' => 'old'], ['q' => 1, '_fragment' => 'new #'], '?q=1#new%20%23'];
    }

    #[DataProvider('queries')]
    public function testDefaultComparison(array $defaults, array $parameters, string $suffix)
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news', $defaults));
        $routes->add('page', new Route('/news/{id}', $defaults));
        $original = $parameters;
        foreach (self::generators($routes) as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('/news'.$suffix, $generator->generate('entry', $parameters));
                self::assertSame('/news/42'.$suffix, $generator->generate('page', ['id' => 42] + $parameters));
                self::assertSame($original, $parameters);
            }
        }
    }

    public function testChangedDefaultsAndReferences()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news', ['q' => 10]));
        $value = 1;
        $parameters = ['q' => &$value];
        foreach (self::generators($routes) as $generator) {
            $value = 1;
            self::assertSame('/news?q=1', $generator->generate('entry', $parameters));
            $value = '010';
            self::assertSame('/news', $generator->generate('entry', $parameters));
            self::assertSame('010', $value);
            $value = 20;
            self::assertSame('/news?q=20', $generator->generate('entry', $parameters));
        }
    }
}
