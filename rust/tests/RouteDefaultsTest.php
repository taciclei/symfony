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
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteDefaultsTest extends TestCase
{
    private function capture(array $params, array $defaults): array
    {
        $matcher = new class(new RouteCollection(), new RequestContext()) extends UrlMatcher {
            public function capture(array $params, array $defaults): array
            {
                return $this->mergeDefaults($params, $defaults);
            }
        };

        return $matcher->capture($params, $defaults);
    }

    #[DataProvider('captures')]
    public function testNamedCapturesPreserveOrderAndArrayState(array $params, array $defaults)
    {
        $before = $defaults;
        $expected = $defaults;
        foreach ($params as $key => $value) {
            if (!is_int($key) && null !== $value) {
                $expected[$key] = $value;
            }
        }

        $actual = $this->capture($params, $defaults);
        self::assertSame($expected, $actual);
        self::assertSame(key($expected), key($actual));
        self::assertSame($before, $defaults);
        $expected[] = $actual[] = 'next';
        self::assertSame($expected, $actual);
    }

    public static function captures(): iterable
    {
        $object = new stdClass();
        $sparse = [0 => 'first', 'gone' => 3, 10 => 4, 'last' => 'kept', 100 => 'x'];
        unset($sparse['gone'], $sparse[100]);
        next($sparse);
        $holes = [0 => null, 2 => null, 4 => null, 'slug' => 'old'];
        unset($holes[0], $holes[2]);
        $empty = [33 => 'gone'];
        unset($empty[33]);
        foreach ([[], $empty, ['foo', 'bar'], $sparse, ['slug' => 'old', 'last' => 0]] as $defaults) {
            foreach ([[], $holes, ['1', null, 3], ['slug' => 'new', 'last' => null], ['last' => false, 'slug' => '', '' => 0], ["a\0\xff" => [$object], '1' => 3, '01' => $object, '1.0' => []]] as $params) {
                yield [$params, $defaults];
            }
        }
    }

    public function testSingleCaptureKeepsTheStateOfAnEmptyDestination()
    {
        $params = ['slug' => 'books'];
        $actual = $this->capture($params, []);
        $actual['slug'] = 'reviews';
        self::assertSame(['slug' => 'books'], $params);

        next($params);
        $defaults = [9 => 1];
        unset($defaults[9]);
        $actual = $this->capture($params, $defaults);
        self::assertSame('slug', key($actual));
        $actual[] = 'next';
        self::assertSame(['slug' => 'books', 10 => 'next'], $actual);

        $slug = 'first';
        $actual = $this->capture(['slug' => &$slug], []);
        $slug = 'second';
        self::assertSame(['slug' => 'first'], $actual);
        self::assertNull(ReflectionReference::fromArrayElement($actual, 'slug'));
    }

    public function testSourceReferencesAreReadByValue()
    {
        $source = 'captured';
        $actual = $this->capture(['slug' => &$source], ['old' => 1]);
        self::assertNull(ReflectionReference::fromArrayElement($actual, 'slug'));
        $source = 'changed';
        self::assertSame('captured', $actual['slug']);
    }

    public function testWritingAnAliasCanChangeALaterCapture()
    {
        $shared = 'old';
        $actual = $this->capture(['first' => true, 'slug' => 'new', 'later' => &$shared], ['slug' => &$shared, 'last' => 'stay']);
        self::assertSame('new', $shared);
        self::assertSame(['slug' => 'new', 'last' => 'stay', 'first' => true, 'later' => 'new'], $actual);
        $shared = 'updated';
        self::assertSame('updated', $actual['slug']);
        self::assertSame('new', $actual['later']);
    }

    public function testAnInvalidTypedAssignmentKeepsEarlierWrites()
    {
        $holder = new class {
            public int $page = 1;
        };
        $first = $last = 0;
        try {
            $this->capture(['first' => 2, 'page' => [], 'last' => 3], ['first' => &$first, 'page' => &$holder->page, 'last' => &$last]);
            self::fail('Expected a typed property error.');
        } catch (TypeError $e) {
            self::assertStringContainsString('page', $e->getMessage());
        }
        self::assertSame(2, $first);
        self::assertSame(1, $holder->page);
        self::assertSame(0, $last);
    }

    public function testVirtualMergeReceivesOriginalCapturesAndDefaults()
    {
        $routes = new RouteCollection();
        $routes->add('article', new Route('/a/{id}', ['_canonical_route' => 'canonical', 'page' => 1], [], ['mapping' => ['id' => 'item']]));
        $matcher = new class($routes, new RequestContext()) extends UrlMatcher {
            public array $calls = [];

            protected function mergeDefaults(array $params, array $defaults): array
            {
                $this->calls[] = [$params, $defaults];

                return parent::mergeDefaults($params, $defaults);
            }
        };
        self::assertSame(['page' => 1, 'id' => '12', '_route' => 'canonical', '_route_mapping' => ['id' => 'item']], $matcher->match('/a/12'));
        self::assertCount(1, $matcher->calls);
        self::assertSame('/a/12', $matcher->calls[0][0][0]);
        self::assertSame('12', $matcher->calls[0][0][1]);
        self::assertSame(['page' => 1], $matcher->calls[0][1]);
    }
}
