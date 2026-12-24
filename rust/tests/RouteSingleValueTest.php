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

final class RouteSingleValueTest extends TestCase
{
    #[DataProvider('fields')]
    public function testReplacingOneValueKeepsTheIndexAndCursor(string $field)
    {
        $route = new Route('/post');
        $get = 'get'.$field;
        $add = 'add'.$field;
        $key = "k\0\xff";
        $route->$add(['first' => 'start', $key => null, 'last' => 'end']);
        $expected = $route->$get();

        foreach (['new', false, null, 0, '0', 3.5, 'updated', ['array'], 'done'] as $value) {
            $expected[$key] = $value;
            self::assertSame($route, $route->$add([$key => $value]));
            self::assertSame($expected, $actual = $route->$get());
            self::assertSame(key($expected), key($actual));
            unset($actual);
        }
        $view = $route->$get();
        $copy = clone $route;
        $route->$add([$key => 'detached']);
        self::assertSame($expected, $view);
        self::assertSame($view, $copy->$get());
        self::assertSame('detached', $route->$get()[$key]);
    }

    #[DataProvider('fields')]
    public function testReplacingValueDoesNotKeepAReference(string $field)
    {
        $get = 'get'.$field;
        $add = 'add'.$field;
        $route = new Route('/');
        $route->$add(['item' => 'old']);
        $value = 'new';
        $route->$add(['item' => &$value]);
        $value = 'changed';
        self::assertSame('new', $route->$get()['item']);
        self::assertNull(ReflectionReference::fromArrayElement($route->$get(), 'item'));
    }

    #[DataProvider('fields')]
    public function testReplacingAReferenceUpdatesIt(string $field)
    {
        $get = 'get'.$field;
        $add = 'add'.$field;
        $route = new Route('/');
        $state = $route->__serialize();
        $value = 'old';
        $state[lcfirst($field)] = ['item' => &$value];
        $route->__unserialize($state);
        unset($state);
        $route->$add(['item' => 'updated']);
        self::assertSame('updated', $value);
        $value = 'changed';
        self::assertSame('changed', $route->$get()['item']);
    }

    #[DataProvider('fields')]
    public function testObjectReplacementIsVisibleToTheDestructor(string $field)
    {
        $route = new Route('/');
        $get = 'get'.$field;
        $add = 'add'.$field;
        $observed = null;
        $object = new class(static function () use (&$observed, $route, $get, $add) {
            $observed = $route->$get()['item'];
            $route->$add(['item' => 'nested']);
        }) {
            public function __construct(private Closure $onRelease)
            {
            }

            public function __destruct()
            {
                ($this->onRelease)();
            }
        };
        $weak = WeakReference::create($object);
        $route->$add(['item' => $object]);
        $route->$add(['item' => $object]);
        unset($object);
        self::assertNotNull($weak->get());
        $route->$add(['item' => 'replacement']);
        self::assertNull($weak->get());
        self::assertSame('replacement', $observed);
        self::assertSame('nested', $route->$get()['item']);
    }

    #[DataProvider('fields')]
    public function testReplacingRetainedAndUnownedArrays(string $field)
    {
        $route = new Route('/');
        $get = 'get'.$field;
        $add = 'add'.$field;
        $log = [];
        $held = [new class($log, $route, $get) {
            public function __construct(private array &$log, private Route $route, private string $get)
            {
            }

            public function __destruct()
            {
                $this->log[] = $this->route->{$this->get}()['item'];
            }
        }];
        $route->$add(['item' => $held]);
        $route->$add(['item' => ['new']]);
        self::assertSame([], $log);
        self::assertSame(['new'], $route->$get()['item']);
        $route->$add(['item' => $held]);
        unset($held);
        self::assertSame([], $log);
        $route->$add(['item' => ['last']]);
        self::assertSame([['last']], $log);
        self::assertSame(['last'], $route->$get()['item']);
    }

    public static function fields(): iterable
    {
        yield 'options' => ['Options'];
        yield 'defaults' => ['Defaults'];
    }

    public function testCapturesSkipNullValuesAndKeepLiveReferences()
    {
        $matcher = new class(new RouteCollection(), new RequestContext()) extends UrlMatcher {
            public function capture(array $values, array $defaults): array
            {
                return $this->mergeDefaults($values, $defaults);
            }
        };
        $first = null;
        $next = 'abc';
        $values = ['before' => &$first, 1 => 'ignored', 'skip' => true, 'item' => &$next, 'last' => null];
        unset($values['skip']);
        $defaults = ['before' => 'before', 'last' => 'last'];
        self::assertSame($defaults + ['item' => 'abc'], $firstResult = $matcher->capture($values, $defaults));
        $first = 'changed';
        $next = null;
        self::assertSame(['before' => 'changed', 'last' => 'last'], $matcher->capture($values, $defaults));
        self::assertSame($defaults + ['item' => 'abc'], $firstResult);
    }
}
