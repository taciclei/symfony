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
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Rust keeps a limited number of expressions, and finds them by the address of their text.
 */
final class RouteManyExpressionsTest extends TestCase
{
    public function testMoreHostsThanRustKeeps()
    {
        $routes = new RouteCollection();
        for ($i = 0; $i < 300; ++$i) {
            $routes->add('host'.$i, new Route('/news', host: '{name}.many'.$i.'.org'));
        }
        $tables = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $context = new RequestContext();
        $matcher = new CompiledUrlMatcher($tables, $context);

        foreach ([0, 63, 64, 255, 256, 299, 0] as $i) {
            $context->setHost('shop.many'.$i.'.org');
            $this->assertSame(['_route' => 'host'.$i, 'name' => 'shop'], $matcher->match('/news'));
        }

        $context->setHost('shop.many300.org');
        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/news');
    }

    public function testTablesThatReuseTheMemoryOfOthers()
    {
        $context = new RequestContext();
        for ($i = 0; $i < 200; ++$i) {
            // The texts have the same length, so PHP gives them the memory of the previous ones.
            $routes = new RouteCollection();
            $routes->add('a', new Route('/news', host: '{name}.'.(100 + $i % 90).'.org'));
            $routes->add('b', new Route('/news', host: '{name}.'.(200 + $i % 90).'.org'));
            $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
            unset($routes);

            $context->setHost('x.'.(200 + $i % 90).'.org');
            $this->assertSame(['_route' => 'b', 'name' => 'x'], $matcher->match('/news'));
            $context->setHost('x.'.(100 + $i % 90).'.org');
            $this->assertSame(['_route' => 'a', 'name' => 'x'], $matcher->match('/news'));
            unset($matcher);
        }
    }
}
