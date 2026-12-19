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
use Symfony\Component\Routing\RouteCompiler;

final class RouteValuesTest extends TestCase
{
    #[DataProvider('maps')]
    public function testOrderedUpdatesAndArrayState(string $field, array $values)
    {
        $route = new Route('/blog');
        $get = 'get'.$field;
        $set = 'set'.$field;
        $add = 'add'.$field;
        $expected = $route->$get();
        $original = $values;
        foreach ($values as $key => $value) {
            $expected[$key] = $value;
        }

        self::assertSame($route, $route->$set($values));
        $actual = $route->$get();
        self::assertSame($expected, $actual);
        self::assertSame(key($expected), key($actual));
        $expected[] = 'next';
        $actual[] = 'next';
        self::assertSame($expected, $actual);

        $snapshot = $route->$get();
        $clone = clone $route;
        $merged = $snapshot;
        foreach (['id' => null, 2 => false, 'name' => 'new'] as $key => $value) {
            $merged[$key] = $value;
        }
        self::assertSame($route, $route->$add(['id' => null, 2 => false, 'name' => 'new']));
        self::assertSame($merged, $route->$get());
        self::assertSame($original, $values);
        self::assertSame($snapshot, $clone->$get());
        self::assertSame($route, $route->$add($merged));
        self::assertSame($merged, $route->$get());
    }

    public static function maps(): iterable
    {
        $holes = [0 => 1, 1 => 2, 2 => 3];
        unset($holes[1]);
        $past = ['id' => 3, 91 => true];
        unset($past[91]);
        $packed = [1, null, false];
        unset($packed[2]);
        $moved = ['first' => true, 'last' => false];
        next($moved);
        foreach (['Defaults', 'Options'] as $field) {
            foreach ([
                'empty' => [],
                'one' => ['_controller' => 'blog.post'],
                'named' => ['id' => '3', 'name' => 'old', 'flag' => false],
                'packed' => [1, '01', null],
                'negative' => [-5 => 'a', -3 => 'b'],
                'binary' => ["a\0\xff" => 'b', '' => null, '01' => false, 1 => true],
                'mixed' => [2 => 'two', 'id' => [1, 2], 0 => false, -1 => null],
                'holes' => $holes,
                'deleted index' => $past,
                'deleted tail' => $packed,
                'cursor' => $moved,
            ] as $label => $map) {
                yield $field.' '.$label => [$field, $map];
            }
        }
    }

    #[DataProvider('fields')]
    public function testValuesDetachFromSourceReferencesButKeepObjects(string $field)
    {
        $route = new Route('/');
        $get = 'get'.$field;
        $value = 5;
        $nested = 8;
        $object = new stdClass();
        $route->{'add'.$field}(['value' => &$value, 'object' => $object, 'nested' => [&$nested]]);
        $value = 6;
        $nested = 9;
        self::assertSame(5, $route->$get()['value']);
        self::assertNull(ReflectionReference::fromArrayElement($route->$get(), 'value'));
        self::assertSame($object, $route->$get()['object']);
        self::assertSame(9, $route->$get()['nested'][0]);
    }

    #[DataProvider('fields')]
    public function testAliasedDestinationAffectsLaterInput(string $field)
    {
        $route = new Route('/');
        $target = 'old';
        $state = $route->__serialize();
        $state[strtolower($field)]['first'] = &$target;
        $route->__unserialize($state);
        $route->{'add'.$field}(['first' => 'new', 'later' => &$target]);

        self::assertSame('new', $target);
        self::assertSame('new', $route->{'get'.$field}()['later']);
    }

    #[DataProvider('fields')]
    public function testTypedReferenceErrorKeepsEarlierWritesAndCachedRoute(string $field)
    {
        $route = new Route('/blog');
        $get = 'get'.$field;
        $holder = new class {
            public int $id = 4;
        };
        $state = $route->__serialize();
        $state[strtolower($field)]['id'] = &$holder->id;
        $route->__unserialize($state);
        $compiled = $route->compile();
        try {
            $route->{'add'.$field}(['before' => true, 'id' => 'bad', 'after' => false]);
            self::fail('Expected the type check on the referenced property.');
        } catch (TypeError $e) {
            self::assertStringContainsString('int', $e->getMessage());
        }
        self::assertTrue($route->$get()['before']);
        self::assertSame(4, $holder->id);
        self::assertArrayNotHasKey('after', $route->$get());
        self::assertSame($compiled, $route->compile());
    }

    #[DataProvider('fields')]
    public function testDestructorObservesIntermediateState(string $field)
    {
        $route = new Route('/');
        $get = 'get'.$field;
        $add = 'add'.$field;
        $observed = [];
        $route->$add(['replace' => new class(static function () use ($route, $get, &$observed) {
            $observed = $route->$get();
        }) {
            public function __construct(private Closure $read)
            {
            }

            public function __destruct()
            {
                ($this->read)();
            }
        }]);
        $route->$add(['first' => true, 'replace' => 'done', 'last' => 'after']);
        self::assertTrue($observed['first']);
        self::assertSame('done', $observed['replace']);
        self::assertArrayNotHasKey('last', $observed);
        self::assertSame('after', $route->$get()['last']);
    }

    #[DataProvider('fields')]
    public function testAllSuccessfulUpdatesInvalidateCompilation(string $field)
    {
        $route = new Route('/blog');
        foreach (['set', 'add'] as $method) {
            foreach ([['flag' => true], []] as $input) {
                $compiled = $route->compile();
                self::assertSame($route, $route->{$method.$field}($input));
                self::assertNotSame($compiled, $route->compile());
            }
        }
    }

    public static function fields(): iterable
    {
        yield ['Defaults'];
        yield ['Options'];
    }

    #[DataProvider('fields')]
    public function testCompiledDestructorRetainsAddMethodFrame(string $field)
    {
        $route = new Route('/blog');
        $state = $route->__serialize();
        $caller = null;
        $state['compiled'] = new class($caller) extends CompiledRoute {
            public function __construct(private mixed &$caller)
            {
                parent::__construct('', '', [], []);
            }

            public function __destruct()
            {
                $this->caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
            }
        };
        $route->__unserialize($state);
        unset($state);
        $route->{'set'.$field}(['marker' => true]);
        self::assertSame('add'.$field, $caller);
    }

    #[DataProvider('fields')]
    public function testLazyRouteOnlyInitializesOnce(string $field)
    {
        $calls = 0;
        $route = (new ReflectionClass(Route::class))->newLazyGhost(static function (Route $route) use (&$calls) {
            ++$calls;
            $route->__construct('/', ['before' => true], [], ['before' => true]);
        });
        self::assertSame(0, $calls);
        $route->{'add'.$field}(['after' => true]);
        self::assertSame(1, $calls);
        self::assertTrue($route->{'get'.$field}()['before']);
        self::assertTrue($route->{'get'.$field}()['after']);
    }

    public function testLocalizedRouteAndCompilerReset()
    {
        $route = new Route('/', ['_canonical_route' => 'home', '_locale' => 'en'], ['_locale' => 'en']);
        $route->addDefaults(['_locale' => 'fr', 'id' => 42]);
        self::assertSame(['_canonical_route' => 'home', '_locale' => 'en', 'id' => 42], $route->getDefaults());
        $route->addDefaults(['_locale' => null]);
        self::assertTrue($route->hasDefault('_locale'));
        self::assertNull($route->getDefault('_locale'));
        $route->setOptions(['compiler_class' => 'Custom', 'flag' => true]);
        self::assertSame('Custom', $route->getOption('compiler_class'));
        self::assertSame(['compiler_class' => RouteCompiler::class], $route->setOptions([])->getOptions());
    }

    public function testSettersDispatchToOverridesEvenWhenEmpty()
    {
        $route = new class('/') extends Route {
            public array $calls = [];

            public function addDefaults(array $defaults): static
            {
                $this->calls[] = ['defaults', $defaults];

                return parent::addDefaults($defaults);
            }

            public function addOptions(array $options): static
            {
                $this->calls[] = ['options', $options];

                return parent::addOptions($options);
            }
        };
        $route->calls = [];
        $route->setDefaults([])->setOptions([])->setDefaults(['id' => 2])->setOptions(['flag' => true]);
        self::assertSame([['defaults', []], ['options', []], ['defaults', ['id' => 2]], ['options', ['flag' => true]]], $route->calls);
        self::assertSame(2, $route->getDefault('id'));
        self::assertTrue($route->getOption('flag'));
    }
}
