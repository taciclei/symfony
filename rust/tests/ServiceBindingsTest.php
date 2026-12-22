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
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\ResolveBindingsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class ServiceBindingsTest extends TestCase
{
    public function testValuePrecedenceForTargets()
    {
        $builder = new ContainerBuilder();
        $cases = [
            'string $display_name' => 'raw',
            'string $displayName' => 'parsed',
            'string $label' => 'parameter',
            '$display_name' => 'raw name',
            '$displayName' => 'parsed name',
            '$label' => 'variable',
        ];
        $services = [];
        foreach ($cases as $name => $expected) {
            $definition = $builder->register($expected, BindingTargetController::class);
            $definition->setBindings(array_map(static fn ($value) => new BoundArgument($value, false), $cases));
            $services[$expected] = $definition;
            unset($cases[$name]);
        }
        (new ResolveBindingsPass())->process($builder);
        foreach ($services as $expected => $definition) {
            self::assertSame([$expected], $definition->getArguments());
        }
    }

    public function testExplicitArgumentsOnlyYieldForEmptyStringsAndAbstractValues()
    {
        $builder = new ContainerBuilder();
        $values = [null, false, 0, '0', [], '', new AbstractArgument('pending')];
        foreach ($values as $i => $value) {
            $builder->register('item.'.$i, BindingTargetController::class)->setArguments([$value])
                ->setBindings(['$label' => new BoundArgument('injected', false)]);
        }

        (new ResolveBindingsPass())->process($builder);
        foreach ($values as $i => $value) {
            self::assertSame(['' === $value || $value instanceof AbstractArgument ? 'injected' : $value], $builder->getDefinition('item.'.$i)->getArguments());
        }
    }

    public function testNameWinsOverTypeAndCombinedKeyWinsOverBoth()
    {
        $builder = new ContainerBuilder();
        $type = BindingCatalog::class;
        $bindings = [
            $type => new BoundArgument(new Reference('type'), false),
            '$catalog' => new BoundArgument(new Reference('name'), false),
            $type.' $catalog' => new BoundArgument(new Reference('both'), false),
        ];
        $a = $builder->register('one', BindingPage::class)->setBindings($bindings);
        unset($bindings[$type.' $catalog']);
        $b = $builder->register('two', BindingPage::class)->setBindings($bindings);
        unset($bindings['$catalog']);
        $c = $builder->register('three', BindingPage::class)->setBindings($bindings);

        (new ResolveBindingsPass())->process($builder);
        self::assertSame('both', (string) $a->getArgument(0));
        self::assertSame('name', (string) $b->getArgument(0));
        self::assertSame('type', (string) $c->getArgument(0));
    }

    public function testSharedBindingCanBeUsedByALaterDefinition()
    {
        $builder = new ContainerBuilder();
        $shared = new BoundArgument("shared\0\xff");
        $first = $builder->register('one', BindingTargetController::class)->setArguments(['present'])->setBindings(['$label' => $shared]);
        $second = $builder->register('two', BindingTargetController::class)->setBindings(['$label' => $shared]);

        (new ResolveBindingsPass())->process($builder);
        self::assertSame(['present'], $first->getArguments());
        self::assertSame(["shared\0\xff"], $second->getArguments());
    }

    public function testTypedReferencesUseBindingsFromRoot()
    {
        $builder = new ContainerBuilder();
        $type = BindingCatalog::class;
        $typed = new TypedReference($type, $type, name: 'named');
        $other = new TypedReference('custom', $type, name: 'named');
        $named = new Reference('named');
        $any = new Reference('any');
        $nested = new Definition(BindingPage::class, [[$typed, new TypedReference($type, $type), $other]]);
        $builder->register('root', BindingPage::class)->setBindings([$type.' $named' => $named, $type => $any])->setArguments([$nested]);

        (new ResolveBindingsPass())->process($builder);
        self::assertSame([[$named, $any, $other]], $nested->getArguments());
    }

    public function testATypeBindingCanSupplyAnExplicitNull()
    {
        $builder = new ContainerBuilder();
        $def = $builder->register('show', BindingPage::class)->setBindings([BindingCatalog::class.' $catalog' => null]);
        (new ResolveBindingsPass())->process($builder);
        self::assertSame([null], $def->getArguments());
    }

    public function testIgnoreAttributesChangesWhichArgumentsCanBeBound()
    {
        $builder = new ContainerBuilder();
        $a = $builder->register('one', BindingPage::class)->setAutowired(true)->addMethodCall('configure');
        $b = $builder->register('two', BindingPage::class)->setAutowired(true)->addMethodCall('configure')->addTag('container.ignore_attributes');
        $a->setBindings(['$format' => new BoundArgument('json', false)]);
        $b->setBindings(['$format' => 'xml']);

        (new ResolveBindingsPass())->process($builder);
        self::assertSame([['configure', []]], $a->getMethodCalls());
        self::assertSame([['configure', ['xml']]], $b->getMethodCalls());
    }

    public function testBindingBridgesAGapWithoutDroppingAnExistingPosition()
    {
        $builder = new ContainerBuilder();
        $one = $builder->register('first', BindingPage::class)->setArguments(['page' => 3])->setBindings(['$catalog' => new Reference('repo')]);
        $two = $builder->register('second', BindingPage::class)->setArguments([1 => 7, 'page' => 8])->setBindings(['$catalog' => new Reference('repo')]);

        (new ResolveBindingsPass())->process($builder);
        self::assertSame(3, $one->getArgument(1));
        self::assertSame(7, $two->getArgument(1));
        self::assertSame([0, 1], array_keys($two->getArguments()));
    }

    public function testErrorIncludesTheBindingSourceAndPassCanBeReused()
    {
        $pass = new ResolveBindingsPass();
        $builder = new ContainerBuilder();
        $builder->register('bad', BindingPage::class)->setBindings(['string $typo' => new BoundArgument('X', true, BoundArgument::DEFAULTS_BINDING, 'services.php')]);
        try {
            $pass->process($builder);
            self::fail('Expected an unused binding.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('of type "string" named "$typo" under "_defaults" in file "services.php"', $e->getMessage());
        }

        $builder = new ContainerBuilder();
        $def = $builder->register('good', BindingTargetController::class)->setBindings(['$label' => 'ok']);
        $pass->process($builder);
        self::assertSame(['ok'], $def->getArguments());
    }

    public function testBindingsCanBeChangedByEarlierDefinitions()
    {
        $builder = new ContainerBuilder();
        $later = (new Definition(BindingTargetController::class))->setBindings(['$label' => 'old']);
        $first = new class($later) extends Definition {
            public int $reads = 0;

            public function __construct(private Definition $later)
            {
                parent::__construct(BindingTargetController::class);
            }

            public function getBindings(): array
            {
                ++$this->reads;
                $this->later->setBindings(['$label' => 'new']);

                return [];
            }
        };
        $builder->setDefinition('first', $first);
        $builder->setDefinition('later', $later);
        (new ResolveBindingsPass())->process($builder);
        self::assertSame(1, $first->reads);
        self::assertSame(['new'], $later->getArguments());
    }
}

final class BindingCatalog
{
}

final class BindingTargetController
{
    public function __construct(#[Target('display_name')] string $label)
    {
    }
}

final class BindingPage
{
    public function __construct(?BindingCatalog $catalog, int $page = 1)
    {
    }

    public function configure(#[Autowire('text')] string $format): void
    {
    }
}
