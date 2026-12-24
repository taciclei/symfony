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
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteImportTest extends TestCase
{
    public static function names(): iterable
    {
        yield 'usual' => ['index'];
        yield 'binary' => ["k\0\xff"];
        yield 'numeric string' => ['042'];
        yield 'packed' => ['0'];
        yield 'negative' => ['-16'];
        yield 'empty' => [''];
    }

    #[DataProvider('names')]
    public function testDisjointImportsPreserveSnapshotsAndRouteIdentity(string $name)
    {
        $route = new Route('/a');
        $source = new RouteCollection();
        $source->add($name, $route);
        $source->add('last', $last = new Route('/b'));
        $target = new RouteCollection();
        $target->addCollection($source);
        $snapshot = $target->all();
        $more = new RouteCollection();
        $more->add('other', $other = new Route('/other'));
        $target->addCollection($more);

        self::assertSame([$name => $route, 'last' => $last], $source->all());
        self::assertSame($source->all(), $snapshot);
        self::assertSame($snapshot + ['other' => $other], $target->all());
        $more->remove('other');
        $target->remove('last');
        $source->remove($name);
        self::assertSame([$name => $route, 'other' => $other], $target->all());
        self::assertSame(['last' => $last], $source->all());
        self::assertSame([$name => $route, 'last' => $last], $snapshot);
        self::assertSame($route, $target->get($name));
    }

    public function testReplacementMovesTheNameToTheEnd()
    {
        $source = new RouteCollection();
        $source->add('new', $new = new Route('/new'));
        $source->add('first', $replacement = new Route('/replacement'));
        $target = new RouteCollection();
        $target->add('first', $original = new Route('/original'));
        $target->add('last', $last = new Route('/last'));
        $snapshot = $target->all();
        $target->addCollection($source);

        self::assertSame(['last' => $last, 'new' => $new, 'first' => $replacement], $target->all());
        self::assertSame(['first' => $original, 'last' => $last], $snapshot);
        self::assertSame(['new' => $new, 'first' => $replacement], $source->all());
    }

    public function testImportedAliasesAndPrioritiesRemainObservable()
    {
        $target = new RouteCollection();
        $target->add('one', new Route('/one'), 10);
        $target->addAlias('two', 'one');
        $target->add('kept', $kept = new Route('/kept'));
        $source = new RouteCollection();
        $source->add('two', $two = new Route('/two'), 40);
        $alias = $source->addAlias('one', 'two');
        $target->addCollection($source);
        self::assertSame(['two' => $two, 'kept' => $kept], $target->all());
        self::assertSame(['one' => $alias], $target->getAliases());
        self::assertSame($two, $target->get('one'));
        self::assertNull($target->getPriority('one'));
        self::assertSame(40, $target->getPriority('two'));
    }

    public function testSelfImportKeepsTheOriginalLoopSemantics()
    {
        $collection = new RouteCollection();
        $collection->add('one', $one = new Route('/one'), 5);
        $collection->add('two', $two = new Route('/two'));
        $collection->addCollection($collection);
        self::assertSame(['one' => $one, 'two' => $two], $collection->all());
        self::assertNull($collection->getPriority('one'));
    }

    public function testOverridesCanObservePreviousWrites()
    {
        $target = new RouteCollection();
        $source = new class($target) extends RouteCollection {
            public array $events = [];

            public function __construct(private RouteCollection $target)
            {
            }

            public function all(): array
            {
                $this->events[] = 'all';

                return ['added' => new Route('/added')];
            }

            public function getAliases(): array
            {
                $this->events[] = array_keys($this->target->all());

                return [];
            }

            public function getResources(): array
            {
                $this->events[] = 'resources';

                return [];
            }
        };
        $target->addCollection($source);
        self::assertSame(['all', ['added'], 'resources'], $source->events);
    }

    public function testRemovedNumericKeyDoesNotChangeAppendPosition()
    {
        $target = new RouteCollection();
        $target->add('12', new Route('/twelve'));
        $target->remove('12');
        $source = new RouteCollection();
        $source->add('live', $live = new Route('/live'));
        $source->add('90', new Route('/ninety'));
        $source->remove('90');
        $target->addCollection($source);
        $actual = $target->all();
        $actual[] = null;
        self::assertSame(['live' => $live, 13 => null], $actual);
    }

    public function testResourceRemovalKeepsLastRouteAliveUntilMethodExit()
    {
        $source = new RouteCollection();
        $target = new RouteCollection();
        $source->add('first', $first = new Route('/first'));
        $source->add('last', $last = new Route('/last'));
        $resource = new class($source, $target, WeakReference::create($first), WeakReference::create($last)) implements ResourceInterface {
            public array $seen = [];
            public bool $active = false;

            public function __construct(private RouteCollection $source, private RouteCollection $target, public WeakReference $first, public WeakReference $last)
            {
            }

            public function __toString(): string
            {
                if ($this->active) {
                    $this->seen[] = array_keys($this->target->all());
                    $this->source->remove(['first', 'last']);
                    $this->target->remove(['first', 'last']);
                    $this->seen[] = [null !== $this->first->get(), null !== $this->last->get()];
                }

                return 'resource';
            }
        };
        $source->addResource($resource);
        $resource->active = true;
        unset($first, $last);
        $target->addCollection($source);

        self::assertSame([['first', 'last'], [false, true]], $resource->seen);
        self::assertNull($resource->last->get());
        self::assertSame([$resource], $target->getResources());
        self::assertSame([], $target->all());
    }

    public function testReplacingSharedRoutesRetainsTheirOldPrioritiesOnlyInTheSnapshot()
    {
        $source = new RouteCollection();
        $source->add('keep', $keep = new Route('/keep'), 5);
        $source->add('reset', $reset = new Route('/reset'), 10);
        $source->add('promote', $promote = new Route('/promote'), -2);
        $snapshot = $source->all();
        $incoming = new RouteCollection();
        $incoming->add('reset', $fresh = new Route('/fresh'));
        $incoming->add('promote', $first = new Route('/first'), 20);
        $incoming->add('normal', $normal = new Route('/normal'));
        $source->addCollection($incoming);

        self::assertSame(['reset' => $reset, 'keep' => $keep, 'promote' => $promote], $snapshot);
        self::assertSame(['promote' => $first, 'keep' => $keep, 'reset' => $fresh, 'normal' => $normal], $source->all());
        self::assertSame(20, $source->getPriority('promote'));
        self::assertSame(5, $source->getPriority('keep'));
        self::assertNull($source->getPriority('reset'));
        self::assertSame(['promote' => $first, 'reset' => $fresh, 'normal' => $normal], $incoming->all());
    }

    public function testLastOwnerSeesPartialMergeAndMayWriteDuringDestruction()
    {
        $target = new RouteCollection();
        $seen = new ArrayObject();
        $old = new class($target, $seen) extends Route {
            public function __construct(private RouteCollection $target, private ArrayObject $seen)
            {
                parent::__construct('/old');
            }

            public function __destruct()
            {
                $this->seen[] = array_keys($this->target->all());
                $this->target->add('extra', new Route('/extra'));
            }
        };
        $target->add('middle', $old);
        $target->add('keep', new Route('/keep'));
        unset($old);
        $source = new RouteCollection();
        foreach (['first', 'middle', 'last'] as $name) {
            $source->add($name, new Route('/'.$name));
        }
        $target->addCollection($source);

        self::assertSame([['keep', 'first']], $seen->getArrayCopy());
        self::assertSame(['keep', 'first', 'extra', 'middle', 'last'], array_keys($target->all()));
    }

    public function testRestoredReferencesAreImportedByValue()
    {
        $source = new RouteCollection();
        $route = new Route('/first');
        $priority = 17;
        (new ReflectionProperty(RouteCollection::class, 'routes'))->setValue($source, ['item' => &$route]);
        (new ReflectionProperty(RouteCollection::class, 'priorities'))->setValue($source, ['item' => &$priority]);
        $target = new RouteCollection();
        $target->addCollection($source);
        $first = $route;
        $route = new Route('/second');
        $priority = 29;
        self::assertSame($first, $target->get('item'));
        self::assertSame(17, $target->getPriority('item'));
        self::assertSame($route, $source->get('item'));
        self::assertSame(29, $source->getPriority('item'));
    }

    public function testDirectHelperCannotWriteToACollection()
    {
        $target = new RouteCollection();
        if (extension_loaded('symfony_rust') && symfony_rust_route_import($target, ['item' => new Route('/item')])) {
            self::fail('Only addCollection may apply an import.');
        }
        self::assertSame([], $target->all());
    }
}
