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
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class InlineGraphTest extends TestCase
{
    public function testSharedDefinitionsCountOccurrencesAndVisitChildrenOnce()
    {
        $walk = $this->walk();
        $first = new Definition('Thing', [new Reference('first')]);
        $second = new Definition('Thing', [new Reference('second')]);
        $root = (new Definition('Controller', [[[$first]], $second, $first]))->setProperty('last', $second);
        $calls = [];
        $items = $walk([$root], null, $calls);

        self::assertSame([$root, $first, $second], iterator_to_array($items, false));
        self::assertSame(1, $items[$root]);
        self::assertSame(2, $items[$first]);
        self::assertSame(2, $items[$second]);
        self::assertSame(['first' => [1, 1, true], 'second' => [1, 1, true]], $calls);
    }

    public function testBackEdgesOnlyIncreaseTheCount()
    {
        $walk = $this->walk();
        $root = new Definition('Page');
        $item = new Definition('Item', [$root, new Reference('inner', 4)]);
        $root->addArgument($item)->setProperty('self', $root);
        $calls = [];
        $items = $walk([$root], null, $calls);

        self::assertCount(2, $items);
        self::assertSame(3, $items[$root]);
        self::assertSame(1, $items[$item]);
        self::assertSame(['inner' => [1, 4, true]], $calls);
    }

    public function testFirstPathDeterminesConstructorPhase()
    {
        $walk = $this->walk();
        $first = (new Definition('Early'))->addMethodCall('set', [new Reference('early')]);
        $second = (new Definition('Late', [new Reference('late')]))->setFactory([new Reference('late_factory'), 'make']);
        $root = (new Definition('Page', [$first]))
            ->setFactory([new Reference('factory'), 'make'])
            ->setProperty('late', $second)
            ->addMethodCall('set', [new Reference('method')])
            ->setConfigurator([new Reference('configurator'), 'configure']);
        $calls = [];
        $walk([$root], null, $calls);

        self::assertSame([
            'early' => [1, 1, true],
            'factory' => [1, 1, true],
            'late' => [1, 1, false],
            'late_factory' => [1, 1, false],
            'method' => [1, 1, false],
            'configurator' => [1, 1, false],
        ], $calls);
    }

    public function testAliasesConvergeAndKeepTheLowestBehavior()
    {
        $walk = $this->walk($builder);
        $builder->setAlias('cart', 'middle');
        $builder->setAlias('middle', '0');
        $root = (new Definition('Page', [new TypedReference('cart', 'Cart', 5), new Reference('00', 2)]))
            ->setProperty('value', [new Reference('middle', 3), new Reference('0', 4), new Reference("0\0", 5)]);
        for ($i = 0; $i < 3; ++$i) {
            $calls = [];
            $walk([$root], null, $calls);
            self::assertSame([0 => [3, 3, true], '00' => [1, 2, true], "0\0" => [1, 5, false]], $calls);
        }
    }

    public function testLazyClosureAndResolvedProxy()
    {
        $walk = $this->walk();
        $proxy = new LazyProxyArgument(new Reference('source'));
        $proxy->setValues([new Reference('source'), [], new Reference('target', 2)]);
        $lazy = (new Definition('Target', [[new Reference('skipped'), 'load']]))->setFactory(['Closure', 'fromCallable']);
        $root = new Definition('Page', [$proxy, $lazy, new LazyProxyArgument(new Reference('unresolved'))]);
        $calls = [];
        $items = $walk([$root], null, $calls);

        self::assertSame([$root, $lazy], iterator_to_array($items, false));
        self::assertSame(['target' => [1, 2, true]], $calls);
    }

    public function testFailedTraversalDoesNotRunGettersTwiceOrLosePartialState()
    {
        $walk = $this->walk();
        $broken = new class extends Definition {
            public int $reads = 0;

            public function getProperties(): array
            {
                ++$this->reads;

                throw new LogicException('custom getter');
            }
        };
        $broken->addArgument(new Reference('nested'));
        $root = new Definition('Page', [new Reference('first'), $broken, new Reference('last')]);
        $calls = [];
        try {
            $walk([$root], null, $calls);
            self::fail('Missing exception.');
        } catch (LogicException $e) {
            self::assertSame('custom getter', $e->getMessage());
        }
        self::assertSame(1, $broken->reads);
        self::assertSame(['first' => [1, 1, true], 'nested' => [1, 1, true]], $calls);
    }

    public function testSuppliedStorageAndCallMapAreExtendedInPlace()
    {
        $walk = $this->walk();
        $root = new Definition('Page', [new Reference('item', 3)]);
        $storage = new SplObjectStorage();
        $calls = ['item' => [5, 4, true]];
        self::assertSame($storage, $walk([$root], $storage, $calls, false));
        self::assertSame(['item' => [6, 3, true]], $calls);
        self::assertSame(1, $storage[$root]);
    }

    public function testDeepArgumentsAndManyDistinctReferences()
    {
        $walk = $this->walk();
        $deep = new Reference('deep');
        for ($i = 0; $i < 48; ++$i) {
            $deep = [$deep];
        }
        foreach ([$deep, array_map(static fn ($i) => new Reference((string) $i), range(1, 65))] as $i => $arguments) {
            $calls = [];
            $walk([new Definition('Page', $arguments)], null, $calls);
            self::assertCount($i ? 65 : 1, $calls);
            self::assertSame([1, 1, true], $calls[$i ? 65 : 'deep']);
        }
    }

    private function walk(?ContainerBuilder &$builder = null): Closure
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);

        return (new ReflectionMethod($dumper, 'getDefinitionsFromArguments'))->getClosure($dumper);
    }
}
