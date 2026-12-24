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
use Symfony\Component\Config\Resource\ResourceInterface;
use Symfony\Component\Routing\Alias;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteAliasImportTest extends TestCase
{
    public static function names(): iterable
    {
        yield 'named' => ['index'];
        yield 'numeric' => ['0'];
        yield 'numeric string' => ['01'];
        yield 'negative' => ['-16'];
        yield 'empty' => [''];
        yield 'binary' => ["k\0\xff"];
    }

    #[DataProvider('names')]
    public function testImportsKeepAliasIdentityAndOrder(string $name)
    {
        $left = new RouteCollection();
        $old = $left->addAlias($name, 'old');
        $other = $left->addAlias('other', 'missing');
        $target = new RouteCollection();
        $target->addCollection($left);
        $before = $target->getAliases();
        $right = new RouteCollection();
        $first = $right->addAlias('first', 'route');
        $last = $right->addAlias($name, 'first');
        $target->addCollection($right);
        $target->add('route', $route = new Route('/a'));

        self::assertSame([$name => $old, 'other' => $other], $before);
        self::assertSame($before, $left->getAliases());
        self::assertSame(['other' => $other, 'first' => $first, $name => $last], $target->getAliases());
        self::assertSame($route, $target->get($name));
        self::assertSame(['first' => $first, $name => $last], $right->getAliases());
        $right->remove('first');
        self::assertSame($first, $target->getAlias('first'));
    }

    public function testRouteAndAliasCanExchangeNamesAcrossSnapshots()
    {
        $target = new RouteCollection();
        $target->add('a', $original = new Route('/before'), 6);
        $old = $target->addAlias('b', 'a');
        $routes = $target->all();
        $aliases = $target->getAliases();
        $source = new RouteCollection();
        $source->add('b', $new = new Route('/after'), -3);
        $alias = $source->addAlias('a', 'b');
        $target->addCollection($source);

        self::assertSame(['a' => $original], $routes);
        self::assertSame(['b' => $old], $aliases);
        self::assertSame(['a' => $alias], $target->getAliases());
        self::assertSame(['b' => $new], $target->all());
        self::assertSame($new, $target->get('a'));
        self::assertNull($target->getPriority('a'));
        self::assertSame(-3, $target->getPriority('b'));
    }

    public function testRankedRouteSnapshotKeepsPriorityOrderWhenHiddenByAliases()
    {
        $source = new RouteCollection();
        $source->add('last', $last = new Route('/last'), -2);
        $source->add('first', $first = new Route('/first'), 9);
        $source->add('normal', $normal = new Route('/normal'));
        $source->add('second', $second = new Route('/second'), 5);
        $target = new RouteCollection();
        $target->addCollection($source);
        $before = $target->all();
        $priorities = new ReflectionProperty(RouteCollection::class, 'priorities');
        self::assertSame(['first' => 9, 'second' => 5, 'last' => -2], $priorities->getValue($target));

        $links = new RouteCollection();
        $a = $links->addAlias('first', 'second');
        $b = $links->addAlias('normal', 'last');
        $target->addCollection($links);

        self::assertSame(['first' => $first, 'second' => $second, 'normal' => $normal, 'last' => $last], $before);
        self::assertSame($before, $source->all());
        self::assertSame(['second' => 5, 'last' => -2], $priorities->getValue($target));
        self::assertSame(['second' => $second, 'last' => $last], $target->all());
        self::assertSame(['first' => $a, 'normal' => $b], $target->getAliases());
        self::assertSame($second, $target->get('first'));
        self::assertSame($last, $target->get('normal'));
    }

    public function testDisjointAppendAndSelfImport()
    {
        $target = new RouteCollection();
        $a = $target->addAlias('a', 'route');
        $source = new RouteCollection();
        $b = $source->addAlias('b', 'a');
        $target->addCollection($source);
        $target->addCollection($target);
        self::assertSame(['a' => $a, 'b' => $b], $target->getAliases());
        self::assertSame(['b' => $b], $source->getAliases());
    }

    public function testRouteDestructorCanObserveAndModifyAnAliasImport()
    {
        $target = new RouteCollection();
        $seen = new ArrayObject();
        $target->add('middle', new class($target, $seen) extends Route {
            public function __construct(private RouteCollection $target, private ArrayObject $seen)
            {
                parent::__construct('/old');
            }

            public function __destruct()
            {
                $this->seen[] = array_keys($this->target->getAliases());
                $this->seen[] = $this->target->getPriority('middle');
                $this->target->addAlias('during', 'new');
            }
        }, 19);
        $source = new RouteCollection();
        foreach (['first', 'middle', 'last'] as $name) {
            $source->addAlias($name, 'replacement');
        }
        $target->addCollection($source);

        self::assertSame([['first'], 19], $seen->getArrayCopy());
        self::assertSame(['first', 'during', 'middle', 'last'], array_keys($target->getAliases()));
        self::assertNull($target->getPriority('middle'));
    }

    public function testAliasGetterObservesImportedRoutes()
    {
        $target = new RouteCollection();
        $source = new class($target) extends RouteCollection {
            public int $calls = 0;

            public function __construct(private RouteCollection $target)
            {
            }

            public function getAliases(): array
            {
                ++$this->calls;

                return ['link' => new Alias($this->target->get('added') ? 'added' : 'absent')];
            }
        };
        $source->add('added', $route = new Route('/new'));
        $target->addCollection($source);
        self::assertSame(1, $source->calls);
        self::assertSame($route, $target->get('link'));
    }

    public function testReferencesAreCopiedByValue()
    {
        $source = new RouteCollection();
        $before = $alias = new Alias('index');
        Closure::bind(static function (RouteCollection $collection, Alias &$value) {
            $collection->aliases['link'] = &$value;
        }, null, RouteCollection::class)($source, $alias);
        $target = new RouteCollection();
        $target->addCollection($source);
        $alias = new Alias('other');
        self::assertSame($before, $target->getAlias('link'));
        self::assertSame($alias, $source->getAlias('link'));
        self::assertNull(ReflectionReference::fromArrayElement($target->getAliases(), 'link'));
    }

    public function testLastAliasSurvivesResourceCallbacks()
    {
        $source = new RouteCollection();
        $target = new RouteCollection();
        $first = $source->addAlias('first', 'external');
        $last = $source->addAlias('last', 'external');
        $resource = new class($source, $target, WeakReference::create($first), WeakReference::create($last)) implements ResourceInterface {
            public array $seen = [];
            public bool $active = false;

            public function __construct(private RouteCollection $source, private RouteCollection $target, public WeakReference $first, public WeakReference $last)
            {
            }

            public function __toString(): string
            {
                if ($this->active) {
                    $this->source->remove(['first', 'last']);
                    $this->target->remove(['first', 'last']);
                    $this->seen[] = [null !== $this->first->get(), null !== $this->last->get()];
                }

                return 'aliases';
            }
        };
        $source->addResource($resource);
        $resource->active = true;
        unset($first, $last);
        $target->addCollection($source);

        self::assertSame([[false, true]], $resource->seen);
        self::assertNull($resource->last->get());
        self::assertSame([], $target->getAliases());
    }

    public function testDirectHelperCannotWriteToACollection()
    {
        $target = new RouteCollection();
        if (extension_loaded('symfony_rust')) {
            self::assertFalse(symfony_rust_alias_import($target, ['name' => new Alias('external')]));
        } else {
            self::assertFalse(function_exists('symfony_rust_alias_import'));
        }
        self::assertSame([], $target->getAliases());
    }
}
