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
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteCollectionPriorityTest extends TestCase
{
    public function testFullRangeTiesAndKeyTypes(): void
    {
        $routes = new RouteCollection();
        $routes->add('1', $one = new Route('/one'));
        $routes->add('01', $first = new Route('/first'), \PHP_INT_MAX);
        $routes->add('low', $low = new Route('/low'), \PHP_INT_MIN);
        $routes->add('-0', $zero = new Route('/zero'));
        $routes->add("a\0\xff", $binary = new Route('/binary'), \PHP_INT_MAX);
        $routes->add('99', new Route('/removed'), 5);
        $routes->remove('99');

        $expected = ['01' => $first, "a\0\xff" => $binary, 1 => $one, '-0' => $zero, 'low' => $low];
        self::assertSame($expected, $snapshot = $routes->all());
        self::assertSame($expected, iterator_to_array($routes));
        $snapshot[] = new Route('/next');
        self::assertSame(100, array_key_last($snapshot));
        self::assertSame($expected, $routes->all());

        $routes->add('01', $replacement = new Route('/last'), \PHP_INT_MAX);
        self::assertSame(["a\0\xff" => $binary, '01' => $replacement, 1 => $one, '-0' => $zero, 'low' => $low], $routes->all());
        self::assertSame($first, $snapshot['01']);
    }

    public function testSparseNumericKeysAndPointerReset(): void
    {
        $routes = new RouteCollection();
        foreach ([0, 1, 2, 3] as $i) {
            $routes->add((string) $i, new Route('/'.$i), $i);
        }
        $routes->remove(['0', '2']);
        self::assertSame([3, 1], array_keys($routes->all()));
        $map = $routes->all();
        next($map);
        self::assertSame(1, key($map));
        (new ReflectionProperty(RouteCollection::class, 'routes'))->setValue($routes, $map);
        self::assertSame(3, key($routes->all()));
        self::assertSame(1, key($map));
        $routes->remove('3');
        self::assertSame([1], array_keys($routes->all()));
    }

    public function testMergeAliasReplacementAndPrefix(): void
    {
        $routes = new RouteCollection();
        $routes->add('one', new Route('/one'), 8);
        $routes->add('two', $two = new Route('/two'), 8);
        $import = new RouteCollection();
        $import->add('one', $one = new Route('/new'), 8);
        $import->addAlias('alias', 'one');
        $routes->addCollection($import);
        $routes->addNamePrefix('shop.');
        self::assertSame(['shop.two' => $two, 'shop.one' => $one], $routes->all());
        self::assertSame($one, $routes->get('shop.alias'));
        $routes->add('shop.alias', $alias = new Route('/top'), 9);
        self::assertSame(['shop.alias' => $alias, 'shop.two' => $two, 'shop.one' => $one], $routes->all());
    }

    public function testRestoredReferencesAndNonIntegerPriorities(): void
    {
        $routes = new RouteCollection();
        $original = new Route('/before');
        $other = new Route('/other');
        $map = new ReflectionProperty(RouteCollection::class, 'routes');
        $priorities = new ReflectionProperty(RouteCollection::class, 'priorities');
        $map->setValue($routes, ['other' => $other, 'first' => &$original]);
        $priorities->setValue($routes, ['first' => 1]);
        $snapshot = $routes->all();
        $original = new Route('/after');
        self::assertSame(['first' => $original, 'other' => $other], $snapshot);
        self::assertSame($original, $routes->get('first'));
        $map->setValue($routes, ['first' => $original, 'other' => $other]);
        $priorities->setValue($routes, ['first' => 1, 'other' => 1.5]);
        self::assertSame(['other' => $other, 'first' => $original], $routes->all());
    }

    public function testIterationRespectsOverridesAndMatchingAfterReplacement(): void
    {
        $routes = new class extends RouteCollection {
            public int $reads = 0;

            public function all(): array
            {
                ++$this->reads;

                return parent::all();
            }
        };
        $routes->add('generic', new Route('/{slug}'));
        $routes->add('specific', new Route('/orders'), 1);
        $matcher = new UrlMatcher($routes, new RequestContext());
        self::assertSame('specific', $matcher->match('/orders')['_route']);
        self::assertSame(1, $routes->reads);
        $routes->add('specific', new Route('/orders'), -1);
        self::assertSame('generic', $matcher->match('/orders')['_route']);
        self::assertSame(2, $routes->reads);
    }

    public function testRemovalReleasesObjectsWhenSnapshotExpires(): void
    {
        $routes = new RouteCollection();
        $routes->add('low', new Route('/low'), -1);
        $routes->add('high', new Route('/high'), 1);
        $snapshot = $routes->all();
        $weak = WeakReference::create($snapshot['high']);
        $copy = clone $routes;
        self::assertNotSame($snapshot['high'], $copy->get('high'));
        $routes->remove('high');
        self::assertNotNull($weak->get());
        unset($snapshot);
        self::assertNull($weak->get());
    }
}
