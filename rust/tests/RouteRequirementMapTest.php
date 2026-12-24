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

final class RouteRequirementMapTest extends TestCase
{
    #[DataProvider('maps')]
    public function testOrderedUpdates(array $input, array $expected)
    {
        $route = new Route('/blog', requirements: ['warm' => '^\d+$', 'abs' => '\Afoo\z', 'value' => 'x']);
        $saved = $input;
        self::assertSame($route, $route->setRequirements($input));
        self::assertSame($expected, $actual = $route->getRequirements());
        self::assertSame(key($expected), key($actual));
        $snapshot = $actual;
        $actual[] = 'tail';
        $expected[] = 'tail';
        self::assertSame($expected, $actual);

        $clone = clone $route;
        $merged = $snapshot;
        $merged['id'] = 'updated';
        $merged[3] = 'new';
        self::assertSame($route, $route->addRequirements(['id' => '^updated$', 3 => '\Anew\z']));
        self::assertSame($merged, $route->getRequirements());
        self::assertSame($snapshot, $clone->getRequirements());
        self::assertSame($saved, $input);
        self::assertSame($merged, unserialize(serialize($route))->getRequirements());
    }

    public static function maps(): iterable
    {
        yield 'empty' => [[], []];
        yield 'plain' => [['id' => '\d+'], ['id' => '\d+']];
        yield 'packed' => [['a', 'b', 'c'], ['a', 'b', 'c']];
        yield 'negative' => [[-6 => '^\d+', -3 => '\Abar\z'], [-6 => '\d+', -3 => 'bar']];
        yield 'mixed' => [['id' => '^a$', 8 => 'x$', '01' => '0'], ['id' => 'a', 8 => 'x', '01' => '0']];
        yield 'anchors' => [['^^a$$', '\A\Ab\z\z', 'a\zb\z', 'x\$'], ['^a$', '\Ab\z\z', 'a\zb\z', 'x\\']];
        yield 'bytes' => [["\0\xff" => "^\0\xff$", '' => "\x80"], ["\0\xff" => "\0\xff", '' => "\x80"]];
        yield 'scalar coercion' => [['id' => 42, true, 1.5], ['id' => '42', '1', '1.5']];
        $holes = ['^a$', 'x', '\Ab\z'];
        unset($holes[1]);
        yield 'holes' => [$holes, [0 => 'a', 2 => 'b']];
        $tail = ['id' => 'a', 87 => 'x'];
        unset($tail[87]);
        yield 'deleted last index' => [$tail, ['id' => 'a']];
        $moved = ['first' => 'a', 'last' => 'b'];
        next($moved);
        yield 'cursor' => [$moved, ['first' => 'a', 'last' => 'b']];
    }

    #[DataProvider('errors')]
    public function testFailureKeepsEarlierWritesAndCachedCompilation(string $method, mixed $invalid, string $exception)
    {
        $route = new Route('/{id}', requirements: ['id' => 'ok', 'keep' => 'yes']);
        $compiled = $route->compile();
        $expected = 'setRequirements' === $method ? ['id' => 'first'] : ['id' => 'first', 'keep' => 'yes'];
        try {
            $route->$method(['id' => '^first$', 'invalid' => $invalid, 'last' => 'never']);
            self::fail('Expected an invalid requirement.');
        } catch (Throwable $e) {
            self::assertSame($exception, $e::class);
            if ($e instanceof InvalidArgumentException) {
                self::assertSame('Routing requirement for "invalid" cannot be empty.', $e->getMessage());
            }
        }
        self::assertSame($expected, $route->getRequirements());
        self::assertSame($compiled, $route->compile());
        $route->addRequirements([]);
        self::assertNotSame($compiled, $route->compile());
    }

    public static function errors(): iterable
    {
        foreach (['addRequirements', 'setRequirements'] as $method) {
            foreach (['', '^$', '\A\z', false, null, [], new stdClass()] as $n => $invalid) {
                yield $method.' '.$n => [$method, $invalid, $n < 4 ? InvalidArgumentException::class : TypeError::class];
            }
        }
    }

    public function testFailureInUncompiledMapUsesTheOriginalLoop()
    {
        $route = new Route('/', requirements: ['seed' => '\Ax\z', 'old' => '^old$']);
        try {
            $route->addRequirements(['old' => 'new', 'bad' => '\A\z', 'later' => 'never']);
            self::fail('Expected an invalid requirement.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Routing requirement for "bad" cannot be empty.', $e->getMessage());
        }
        self::assertSame(['seed' => 'x', 'old' => 'new'], $route->getRequirements());
    }

    public function testStringConversionObservesEarlierWritesAndCanReenter()
    {
        $route = new Route('/', requirements: ['before' => '^old$']);
        $pattern = new class($route) implements Stringable {
            public array $seen = [];

            public function __construct(private Route $route)
            {
            }

            public function __toString(): string
            {
                $this->seen = $this->route->getRequirements();
                $this->route->addRequirements(['nested' => '\Ayes\z']);

                return '^after$';
            }
        };
        $route->addRequirements(['before' => 'new', 'item' => $pattern, 'last' => 'end']);
        self::assertSame(['before' => 'new'], $pattern->seen);
        self::assertSame(['before' => 'new', 'nested' => 'yes', 'item' => 'after', 'last' => 'end'], $route->getRequirements());
    }

    public function testSharedReferenceIsReadAfterPreviousWrite()
    {
        $shared = 'old';
        $route = new Route('/');
        $state = $route->__serialize();
        $state['requirements'] = ['first' => &$shared];
        $route->__unserialize($state);
        $route->addRequirements(['first' => '^updated$', 'last' => &$shared]);
        self::assertSame('updated', $shared);
        $shared = 'changed';
        self::assertSame(['first' => 'changed', 'last' => 'updated'], $route->getRequirements());
        self::assertNull(ReflectionReference::fromArrayElement($route->getRequirements(), 'last'));
    }

    public function testRenormalizingSharedInputDetachesIt()
    {
        $route = new Route('/', requirements: ['id' => '^^first$$']);
        $snapshot = $route->getRequirements();
        $route->addRequirements($snapshot);
        self::assertSame(['id' => '^first$'], $snapshot);
        self::assertSame(['id' => 'first'], $route->getRequirements());
    }

    public function testLocalizedRouteSkipsOnlyTheExistingLocale()
    {
        $route = new Route('/{id}', ['_locale' => 'en', '_canonical_route' => 'article'], ['_locale' => 'en']);
        $route->addRequirements(['_locale' => '^$', 'id' => '^a$']);
        self::assertSame(['_locale' => 'en', 'id' => 'a'], $route->getRequirements());
        $route->setRequirements(['_locale' => '^fr$', 'id' => 'b']);
        self::assertSame(['_locale' => 'fr', 'id' => 'b'], $route->getRequirements());
    }

    public function testDestructorSeesTheAddMethodWhenReplacingRequirements()
    {
        $route = new Route('/blog', requirements: ['id' => '^first$']);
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
        $route->setRequirements(['id' => '^last$']);
        self::assertSame('addRequirements', $caller);
        self::assertSame('last', $route->getRequirement('id'));
    }

    public function testLazyRouteKeepsItsInitialRequirements()
    {
        $calls = 0;
        $route = (new ReflectionClass(Route::class))->newLazyGhost(static function (Route $route) use (&$calls) {
            ++$calls;
            $route->__construct('/', requirements: ['before' => '^first$']);
        });
        self::assertSame(0, $calls);
        $route->addRequirements(['after' => 'last']);
        self::assertSame(1, $calls);
        self::assertSame(['before' => 'first', 'after' => 'last'], $route->getRequirements());
    }

    public function testEmptyReplacementStillReleasesTheCompiledRoute()
    {
        $route = new Route('/{id}', requirements: ['id' => '\d+']);
        $first = $route->compile();
        self::assertSame($route, $route->setRequirements([]));
        self::assertSame([], $route->getRequirements());
        self::assertNotSame($first, $route->compile());
    }

    public function testReplacementStillCallsTheOverride()
    {
        $route = new class('/') extends Route {
            public array $calls = [];

            public function addRequirements(array $requirements): static
            {
                $this->calls[] = [$this->getRequirements(), $requirements];

                return parent::addRequirements($requirements);
            }
        };
        $route->setRequirements(['id' => '^a$'])->setRequirements(['item' => 'b']);
        self::assertSame([[[], []], [[], ['id' => '^a$']], [[], ['item' => 'b']]], $route->calls);
        self::assertSame(['item' => 'b'], $route->getRequirements());
    }
}
