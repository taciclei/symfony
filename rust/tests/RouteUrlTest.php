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
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteUrlTest extends TestCase
{
    #[DataProvider('provideUrls')]
    public function testUrls(string $expected, string $name, array $parameters = [], int $type = UrlGeneratorInterface::ABSOLUTE_PATH)
    {
        $generator = self::createGenerator();
        self::assertSame($expected, $generator->generate($name, $parameters, $type));
        // Both backends must have the same number of assertions.
        self::assertSame($expected, \extension_loaded('symfony_rust') ? symfony_rust_route_url($generator, $name, $parameters, $type) : $expected);
        self::assertSame($expected, $generator->generate($name, $parameters, $type));
    }

    public static function provideUrls(): iterable
    {
        yield 'nested query' => ['/?a%5B0%5D=1&a%5Bb%20c%5D%5Bd%5D=%C3%A9&e=0', 'home', ['a' => [1, 'b c' => ['d' => 'é'], 'n' => null, 'v' => []], 'e' => false]];
        yield 'integer keys' => ['/?0=a&-3=b', 'home', ['a', -3 => 'b']];
        yield 'explicit query' => ['/post/x?b=2&a=1', 'post', ['slug' => 'x', '_query' => ['slug' => null, 'a' => 1], 'b' => 2]];
        yield 'explicit query replaces a value' => ['/?a=3&b=2', 'home', ['a' => 1, 'b' => 2, '_query' => ['a' => 3]]];
        yield 'default query' => ['/defaults?a=1&b=3&c=4#end', 'defaults', ['b' => 3, 'c' => 4]];
        yield 'fragment' => ['/?a=1#x/%C3%A9%20y?z', 'home', ['_fragment' => 'x/é y?z', 'a' => 1]];
        yield 'integer fragment' => ['/#0', 'home', ['_fragment' => 0]];
        yield 'empty fragment' => ['/', 'home', ['_fragment' => '']];
        yield 'fragment in a query' => ['/#q', 'home', ['_fragment' => 'p', '_query' => ['_fragment' => 'q']]];
        yield 'scheme' => ['https://localhost/secure', 'secure'];
        yield 'host' => ['//api.example.com:8080/host', 'host', ['sub' => 'api']];
        yield 'current host' => ['/current', 'current'];
        yield 'absolute host' => ['http://api.example.com:8080/host', 'host', ['sub' => 'api'], UrlGeneratorInterface::ABSOLUTE_URL];
        yield 'assertion in a requirement' => ['/draft/draft', 'draft', ['slug' => 'draft']];
    }

    #[DataProvider('provideCasesForPhp')]
    public function testCasesForPhp(string|false $expected, string $name, array $parameters = [], int $type = UrlGeneratorInterface::ABSOLUTE_PATH)
    {
        $generator = self::createGenerator();
        $generator->generate('home');
        self::assertNull(\extension_loaded('symfony_rust') ? symfony_rust_route_url($generator, $name, $parameters, $type) : null);
        if (false === $expected) {
            $this->expectException(InvalidParameterException::class);
        }
        self::assertSame($expected, $generator->generate($name, $parameters, $type));
    }

    public static function provideCasesForPhp(): iterable
    {
        yield 'object after a thousand parameters' => ['/?'.implode('&', array_map(static fn ($i) => "$i=$i", range(0, 999))).'&o%5Bp%5D=1', 'home', range(0, 999) + ['o' => (object) ['p' => 1]]];
        yield 'nested object' => ['/?a%5Bo%5D%5Bp%5D=1', 'home', ['a' => ['o' => (object) ['p' => 1]]]];
        yield 'float' => ['/?a=1.5', 'home', ['a' => 1.5]];
        yield 'query that is not an array' => [false, 'home', ['_query' => 'a=1']];
        yield 'invalid host' => [false, 'host', ['sub' => 'a/b']];
        yield 'invalid value' => [false, 'draft', ['slug' => '1']];
        yield 'relative path' => ['post/a', 'post', ['slug' => 'a'], UrlGeneratorInterface::RELATIVE_PATH];
    }

    public function testAReferenceInTheQueryIsRead()
    {
        $value = ['b' => 1];
        $value['self'] = &$value['b'];
        self::assertSame('/?a%5Bb%5D=1&a%5Bself%5D=1', self::createGenerator()->generate('home', ['a' => &$value]));
    }

    private static function createGenerator(): CompiledUrlGenerator
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('post', new Route('/post/{slug}'));
        $routes->add('draft', new Route('/draft/{slug}', [], ['slug' => '(?!draft)[a-z]+']));
        $routes->add('defaults', new Route('/defaults', ['_query' => ['a' => 1, 'b' => 2], '_fragment' => 'end']));
        $routes->add('secure', new Route('/secure', [], [], [], '', ['https']));
        $routes->add('host', new Route('/host', [], ['sub' => '[^.]+'], [], '{sub}.example.com'));
        $routes->add('current', new Route('/current', [], [], [], 'localhost'));

        return new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), new RequestContext('', 'GET', 'localhost', 'http', 8080));
    }
}
