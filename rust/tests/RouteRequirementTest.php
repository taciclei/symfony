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

final class RouteRequirementTest extends TestCase
{
    #[DataProvider('patterns')]
    public function testOnePairOfAnchors(string $pattern, string $expected)
    {
        $route = new Route('/{item}');
        $route->setRequirement('item', $pattern);
        self::assertSame($expected, $route->getRequirement('item'));
        $route->setRequirement('item', 'original');
        self::assertSame($route, $route->setRequirement(key: 'item', regex: $pattern));
        self::assertSame($expected, $route->getRequirement('item'));
        $route->addRequirements(['other' => $pattern]);
        self::assertSame(['item' => $expected, 'other' => $expected], $route->getRequirements());
        $route->setRequirements(['last' => $pattern]);
        self::assertSame(['last' => $expected], $route->getRequirements());
    }

    public static function patterns(): iterable
    {
        yield 'unchanged' => ['a|b', 'a|b'];
        yield 'one dollar' => ['a$$', 'a$'];
        yield 'one caret' => ['^^a', '^a'];
        yield 'both' => ['^a$', 'a'];
        yield 'absolute' => ['\Afoo\z', 'foo'];
        yield 'adjacent start anchors' => ['^\Afoo', '\Afoo'];
        yield 'mixed' => ['\Afoo$', 'foo'];
        yield 'adjacent end anchors' => ['a\z$', 'a\z'];
        yield 'earlier occurrence' => ['a\zb\z', 'a\zb\z'];
        yield 'escaped slash' => ['\\\\z', '\\'];
        yield 'non-ASCII bytes' => ["^\0\xff$", "\0\xff"];
        yield 'numeric string' => ['^0$', '0'];
    }

    public function testAnEmptyRequirementLeavesTheCompiledRouteUntouched()
    {
        $route = new Route('/{item}', requirements: ['item' => 'ok']);
        $compiled = $route->compile();
        foreach (['', '^', '$', '^$', '\A', '\z', '\A\z', '^\z', '\A$'] as $pattern) {
            try {
                $route->setRequirement('item', $pattern);
                self::fail('Expected an invalid requirement.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('Routing requirement for "item" cannot be empty.', $e->getMessage());
            }
            self::assertSame('ok', $route->getRequirement('item'));
            self::assertSame($compiled, $route->compile());
        }
        $route->setRequirement('item', '^changed$');
        self::assertNotSame($compiled, $route->compile());
    }

    public function testPartialBatchOnFailure()
    {
        $route = new Route('/{item}', requirements: ['item' => 'ok']);
        $compiled = $route->compile();

        try {
            $route->addRequirements(['item' => '^new$', 'other' => '\A\z', 'last' => 'skipped']);
            self::fail('Expected an invalid requirement.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Routing requirement for "other" cannot be empty.', $e->getMessage());
        }

        self::assertSame(['item' => 'new'], $route->getRequirements());
        self::assertSame($compiled, $route->compile());
    }

    public function testStringConversionCanWriteToTheSameRoute()
    {
        $route = new Route('/{item}');
        $pattern = new class($route) implements Stringable {
            public int $calls = 0;

            public function __construct(private Route $route)
            {
            }

            public function __toString(): string
            {
                ++$this->calls;
                $this->route->setRequirement('first', '^nested$');

                return '\Aouter\z';
            }
        };
        $route->addRequirements(['item' => $pattern]);
        self::assertSame(1, $pattern->calls);
        self::assertSame(['first' => 'nested', 'item' => 'outer'], $route->getRequirements());
    }

    public function testLocalizedRouteGuardsPrecedeNormalization()
    {
        $route = new Route('/fr', ['_locale' => 'fr', '_canonical_route' => 'home'], ['_locale' => 'fr']);
        $route->setRequirement('_locale', '^$');
        $route->addRequirements(['_locale' => '', 'item' => '\Afoo\z']);
        self::assertSame(['_locale' => 'fr', 'item' => 'foo'], $route->getRequirements());
    }
}
