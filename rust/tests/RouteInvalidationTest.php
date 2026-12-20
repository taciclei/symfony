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
use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\Route;

final class RouteInvalidationTest extends TestCase
{
    public static function methods(): iterable
    {
        foreach (['Options', 'Defaults', 'Requirements'] as $field) {
            foreach (['add', 'set'] as $action) {
                yield $action.$field => [$action.$field, lcfirst($field)];
            }
        }
    }

    #[DataProvider('methods')]
    public function testInvalidationIncludesCompilationCreatedDuringAWrite(string $method, string $field)
    {
        $route = new Route('/blog');
        $observed = new ArrayObject();
        $value = new class($route, $observed) {
            public function __construct(private Route $route, private ArrayObject $observed)
            {
            }

            public function __destruct()
            {
                $this->observed[] = $this->route->compile();
            }
        };
        $state = $route->__serialize();
        $state[$field]['item'] = $value;
        $route->__unserialize($state);
        unset($state, $value);
        self::assertNull($route->__serialize()['compiled']);
        self::assertSame($route, $route->$method(['item' => 'changed']));
        self::assertCount(1, $observed);
        self::assertNull($route->__serialize()['compiled']);
        self::assertNotSame($observed[0], $route->compile());
    }

    #[DataProvider('methods')]
    public function testReferencedCompilationTracksTheLiveCache(string $method, string $field)
    {
        $route = new Route('/blog');
        $compiled = null;
        Closure::bind(static function (Route $route, ?CompiledRoute &$cache) {
            $route->compiled = &$cache;
        }, null, Route::class)($route, $compiled);
        $route->$method(['item' => 'first']);
        self::assertNull($compiled);
        self::assertSame('first', $route->__serialize()[$field]['item']);
        $old = $route->compile();
        self::assertSame($old, $compiled);
        $route->$method(['item' => 'second']);
        self::assertNull($compiled);
        self::assertSame('second', $route->__serialize()[$field]['item']);
        self::assertNotSame($old, $route->compile());
        self::assertSame($compiled, $route->compile());
    }

    #[DataProvider('methods')]
    public function testCacheCanBeRebuiltAndInvalidatedAcrossNoOpCalls(string $method, string $field)
    {
        $route = new Route('/blog');
        foreach ([['item' => 'same'], ['item' => 'same'], [], []] as $input) {
            $old = $route->compile();
            self::assertSame($route, $route->$method($input));
            self::assertNull($route->__serialize()['compiled']);
            self::assertNotSame($old, $route->compile());
            if ($input) {
                self::assertSame('same', $route->__serialize()[$field]['item']);
            }
        }
    }

    public function testRequirementConversionRecompilesDuringTheLoop()
    {
        $route = new Route('/blog');
        $value = new class($route) implements Stringable {
            public ?CompiledRoute $compiled = null;

            public function __construct(private Route $route)
            {
            }

            public function __toString(): string
            {
                $this->compiled = $this->route->compile();

                return '^abc$';
            }
        };
        $route->addRequirements(['item' => $value]);
        self::assertSame('abc', $route->getRequirement('item'));
        self::assertInstanceOf(CompiledRoute::class, $value->compiled);
        self::assertNull($route->__serialize()['compiled']);
        self::assertNotSame($value->compiled, $route->compile());
    }
}
