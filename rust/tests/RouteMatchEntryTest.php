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
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteMatchEntryTest extends TestCase
{
    private function compiler(): Closure
    {
        $dumper = new CompiledUrlMatcherDumper(new RouteCollection());
        $compile = (new ReflectionMethod($dumper, 'compileRoute'))->getClosure($dumper);
        $conditions = ['' => null];
        $compile(new Route('/first'), 'first', null, false, false, $conditions);

        return $compile;
    }

    public static function entries(): iterable
    {
        yield 'empty' => [[], [], [], null];
        yield 'literal host' => [['_controller' => 'shop'], ['GET'], ['https'], 'shop.test'];
        yield 'captures' => [['id' => null], ['POST'], [], ['region', 'id']];
        yield 'reserved name' => [['_route' => 'ignored', 'id' => '42'], [], [], []];
        yield 'canonical' => [['_canonical_route' => 'page', '_locale' => 'fr'], ['GET'], [], []];
        yield 'null canonical' => [['_canonical_route' => null], [], ['https'], null];
        yield 'false canonical' => [['_canonical_route' => false], ['GET'], [], null];
        yield 'two reserved names' => [['_route' => 1, '_canonical_route' => 'home'], [], [], []];
        yield 'keys' => [[9 => null, '01' => 'padded', -3 => 42, '' => 7], [], [], []];
        yield 'binary' => [["a\0\xff" => 'key', '_canonical_route' => "\0\xff"], ["A\0B"], [], []];
        yield 'duplicates' => [[], ['get', 'GET', 'head', 'get'], ['HTTP', 'https', 'http'], null];
        yield 'numeric' => [[], ['-1', '0', '01', '12'], ['0', '1'], []];
        yield 'sparse' => [[], [3 => 'GET', 8 => 'POST'], [7 => 'HTTP'], null];
        yield 'named restrictions' => [[], ['read' => 'get'], ['secure' => 'HTTPS'], null];
        yield 'object identity' => [['object' => new stdClass()], [], [], []];
    }

    #[DataProvider('entries')]
    public function testEntry(array $defaults, array $methods, array $schemes, string|array|null $vars)
    {
        $route = new Route('/page', $defaults, schemes: $schemes, methods: $methods);
        $expected = $defaults;
        $name = $expected['_canonical_route'] ?? 'page.fr';
        if (isset($expected['_canonical_route'])) {
            unset($expected['_canonical_route']);
        }
        $conditions = ['' => null];
        $compile = $this->compiler();
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$slash, $variable]) {
            $entry = $compile($route, 'page.fr', $vars, $slash, $variable, $conditions);
            self::assertSame([
                ['_route' => $name] + $expected,
                $vars,
                array_flip($route->getMethods()) ?: null,
                array_flip($route->getSchemes()) ?: null,
                $slash,
                $variable,
                null,
            ], $entry);
        }
        self::assertSame(['' => null], $conditions);
        self::assertSame($defaults, $route->getDefaults());
    }

    public function testReferencesAndCopies()
    {
        $route = new Route('/');
        $canonical = 'home';
        $id = 12;
        $defaults = ['_canonical_route' => &$canonical, 'id' => &$id, 'other' => 1];
        (new ReflectionProperty($route, 'defaults'))->setValue($route, $defaults);
        $conditions = ['' => null];
        $compile = $this->compiler();
        $row = $compile($route, 'homepage', null, false, false, $conditions);
        $canonical = 'changed';
        $id = 42;
        self::assertSame(['_route' => 'home', 'id' => 42, 'other' => 1], $row[0]);
        $row[0]['other'] = 10;
        self::assertSame(1, $route->getDefault('other'));
        $row[0]['id'] = 8;
        self::assertSame(8, $id);
        self::assertSame('changed', $compile($route, 'homepage', null, false, false, $conditions)[0]['_route']);
    }

    public function testGetterOrderAndMutation()
    {
        $route = new class('/') extends Route {
            public array $calls = [];

            public function getDefaults(): array
            {
                $this->calls[] = 'defaults';

                return parent::getDefaults();
            }

            public function getCondition(): string
            {
                $this->calls[] = 'condition';
                $this->setDefault('later', true);

                return '';
            }

            public function getMethods(): array
            {
                $this->calls[] = 'methods';
                $this->setSchemes('https');

                return ['POST'];
            }

            public function getSchemes(): array
            {
                $this->calls[] = 'schemes';

                return parent::getSchemes();
            }
        };
        $conditions = ['' => null];
        $row = ($this->compiler())($route, 'home', null, false, false, $conditions);
        self::assertSame(['defaults', 'condition', 'methods', 'schemes'], $route->calls);
        self::assertSame([['_route' => 'home'], null, ['POST' => 0], ['https' => 0], false, false, null], $row);
        self::assertTrue($route->getDefault('later'));
    }

    public function testLazyRouteAndSubsequentChanges()
    {
        $calls = 0;
        $lazy = (new ReflectionClass(Route::class))->newLazyGhost(static function (Route $route) use (&$calls) {
            ++$calls;
            $route->__construct('/', ['key' => 'first'], methods: ['GET']);
        });
        $compile = $this->compiler();
        $conditions = ['' => null];
        $first = $compile($lazy, 'home', null, false, false, $conditions);
        self::assertSame(1, $calls);
        $lazy->setDefault('key', 'second')->setMethods('POST');
        $second = $compile($lazy, 'home', null, false, false, $conditions);
        self::assertSame('first', $first[0]['key']);
        self::assertSame(['GET' => 0], $first[2]);
        self::assertSame('second', $second[0]['key']);
        self::assertSame(['POST' => 0], $second[2]);
    }

    public function testConditionAndCanonicalName()
    {
        $routes = new RouteCollection();
        $routes->add('first', new Route('/first'));
        $routes->add('item.fr', new Route('/fr/{id}', ['_canonical_route' => 'item'], condition: 'context.getMethod() == "GET"'));
        $routes->add('fallback', new Route('/fr/{id}'));
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $context = new RequestContext();
        $matcher = new CompiledUrlMatcher($compiled, $context);
        self::assertSame('item', $matcher->match('/fr/2')['_route']);
        $context->setMethod('POST');
        self::assertSame('fallback', $matcher->match('/fr/2')['_route']);
    }
}
