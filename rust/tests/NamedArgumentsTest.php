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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveNamedArgumentsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

final class NamedArgumentsTest extends TestCase
{
    public function testRepeatedPositionUsesLastValueAndName()
    {
        $builder = new ContainerBuilder();
        $class = NamedServiceController::class;
        $first = $builder->register('first', $class)->setArguments([1 => 'old', '$label' => 'new']);
        $second = $builder->register('second', $class)->setArguments(['$label' => 'old', 1 => 'new']);
        $auto = $builder->register('auto', $class)->setAutowired(true)->setArguments(['$label' => null]);
        $both = $builder->register('both', $class)->setArguments(['$label' => 'A', 0 => 'B']);
        (new ResolveNamedArgumentsPass())->process($builder);

        self::assertSame(['label' => 'new'], $first->getArguments());
        self::assertSame([1 => 'new'], $second->getArguments());
        self::assertSame([1 => null], $auto->getArguments());
        self::assertSame(['B', 'A'], $both->getArguments());
    }

    public function testVariadicValuesIgnoreTheirKeysAndOverwritePositions()
    {
        $builder = new ContainerBuilder();
        $one = new Reference('one');
        $two = new Reference('two');
        $def = $builder->register('handler', NamedServiceController::class);
        $def->setArguments([3 => 'old', '$items' => ['key' => $one, -5 => $two], '$id' => 1, '$label' => "A\0\xff"]);
        $def->addMethodCall('configure', ['$tail' => ['a', 'b'], 1 => 'x', '$start' => false], true);
        $def->addMethodCall('configure', ['$tail' => []]);
        $def->addMethodCall('configure', ['$tail' => 'single']);

        (new ResolveNamedArgumentsPass())->process($builder);
        self::assertSame([1, "A\0\xff", $one, $two], $def->getArguments());
        self::assertSame([['configure', [false, 'x', 'b'], true], ['configure', []], ['configure', ['tail' => 'single']]], $def->getMethodCalls());
    }

    public function testPreservesNumericGapsAndInputOrderWithoutNamedArguments()
    {
        $builder = new ContainerBuilder();
        $def = $builder->register('plain')->setArguments([3 => 'third', -2 => null, 1 => false]);
        $def->addMethodCall('none', [7 => 'seventh', 2 => 'second']);
        $def->addMethodCall('drop')->removeMethodCall('drop');
        (new ResolveNamedArgumentsPass())->process($builder);
        self::assertSame([3 => 'third', -2 => null, 1 => false], $def->getArguments());
        self::assertSame([['none', [7 => 'seventh', 2 => 'second']], ['added', []]], $def->addMethodCall('added')->getMethodCalls());
    }

    public function testTypedParametersFillOnlyUnclaimedPositions()
    {
        $builder = new ContainerBuilder();
        $special = new Reference('special');
        $shared = new Reference('shared');
        $def = $builder->register('typed', NamedServiceController::class);
        $def->addMethodCall('inject', ['$first' => null, NamedDependency::class => $shared]);
        $def->addMethodCall('inject', [NamedDependency::class => $shared, '$second' => $special]);
        (new ResolveNamedArgumentsPass())->process($builder);

        self::assertSame([['inject', [null, $shared]], ['inject', [$shared, $special]]], $def->getMethodCalls());
    }

    public function testChildAndFactoryUseDifferentMethodSignatures()
    {
        $builder = new ContainerBuilder();
        $builder->register('base', NamedServiceController::class);
        $child = new ChildDefinition('base');
        $builder->setDefinition('child', $child->setArguments(['$label' => 'L', '$id' => 1]));
        $factory = $builder->register('factory', NamedServiceController::class);
        $factory->setFactory([NamedServiceController::class, 'make'])->setArguments(['$name' => 'X', '$number' => 2]);
        $factory->addMethodCall('CONFIGURE', ['$start' => 3]);
        (new ResolveNamedArgumentsPass())->process($builder);

        self::assertSame([1, 'L'], $child->getArguments());
        self::assertSame([2, 'X'], $factory->getArguments());
        self::assertSame([['CONFIGURE', [3]]], $factory->getMethodCalls());
    }

    public function testContextsAndNestedCallsRemainVisible()
    {
        $builder = new ContainerBuilder();
        $root = $builder->register('root', NamedServiceController::class);
        $nested = (new Definition(NamedServiceController::class))->setArguments(['$id' => 13]);
        $root->setArguments(['$label' => $label = new AbstractArgument('missing'), '$id' => $nested]);
        $root->setProperty('message', $prop = new AbstractArgument('required'));
        $root->addMethodCall('configure', ['$start' => $start = new AbstractArgument()]);
        $root->setConfigurator([(new Definition(NamedServiceController::class))->setArguments(['$id' => 14]), 'configure']);

        (new ResolveNamedArgumentsPass())->process($builder);
        self::assertSame('Argument "$label" of service "root" is abstract: missing.', $label->getTextWithContext());
        self::assertSame('Argument "$start" of method call "root::configure()" is abstract.', $start->getTextWithContext());
        self::assertSame('Property "message" of service "root" is abstract: required.', $prop->getTextWithContext());
        self::assertSame([13], $nested->getArguments());
        self::assertSame([14], $root->getConfigurator()[0]->getArguments());
    }

    public function testReferencesAreDetachedOnlyOnReassignment()
    {
        $builder = new ContainerBuilder();
        $text = 'initial';
        $numeric = $builder->register('numeric')->setArguments([&$text]);
        $named = $builder->register('named', NamedServiceController::class)->setArguments(['$id' => &$text, '$label' => 'L', '$items' => [&$text]]);
        (new ResolveNamedArgumentsPass())->process($builder);

        $text = 'later';
        self::assertSame(['later'], $numeric->getArguments());
        self::assertSame(['initial', 'L', 'initial'], $named->getArguments());
    }

    public function testMethodFailureLeavesEarlierCallsUncommitted()
    {
        $builder = new ContainerBuilder();
        $def = $builder->register('controller', NamedServiceController::class)->setArguments(['$wrong' => 'later']);
        $def->addMethodCall('configure', ['$start' => 5]);
        $def->addMethodCall('configure', ['$invalid' => 6]);
        try {
            (new ResolveNamedArgumentsPass())->process($builder);
            self::fail('Expected an invalid parameter.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('NamedServiceController::configure()', $e->getMessage());
            self::assertStringContainsString('"$invalid"', $e->getMessage());
        }
        self::assertSame(['$start' => 5], $def->getMethodCalls()[0][1]);
        self::assertSame(['$wrong' => 'later'], $def->getArguments());
    }

    public function testCustomReflectionAndDefinitionWritesStayObservable()
    {
        $builder = new ContainerBuilder();
        $def = new class extends Definition {
            public array $writes = [];

            public function setArguments(array $arguments): static
            {
                $this->writes[] = $arguments;

                return parent::setArguments($arguments);
            }
        };
        $builder->setDefinition('custom', $def->setArguments(['$thing' => 'new']));
        $pass = new class extends ResolveNamedArgumentsPass {
            public array $methods = [];

            protected function getReflectionMethod(Definition $definition, string $method): ReflectionFunctionAbstract
            {
                $this->methods[] = $method;

                return new ReflectionFunction(static fn ($thing) => $thing);
            }
        };
        $pass->process($builder);
        self::assertSame(['__construct'], $pass->methods);
        self::assertSame([['$thing' => 'new'], ['new'], ['new']], $def->writes);
    }

    public function testExclusionAppliesToRootsOnly()
    {
        $builder = new ContainerBuilder();
        $nested = (new Definition(NamedServiceController::class))->setArguments(['$id' => 4])->addTag('container.excluded');
        $skipped = $builder->register('skip')->setArguments(['$missing' => 1])->addTag('container.excluded');
        $builder->register('outer')->setArguments([['inside' => $nested]]);
        (new ResolveNamedArgumentsPass())->process($builder);
        self::assertSame(['$missing' => 1], $skipped->getArguments());
        self::assertSame([4], $nested->getArguments());
    }
}

final class NamedDependency
{
}

final class NamedServiceController
{
    public function __construct($id, $label = '', ...$items)
    {
    }

    public static function make($number, $name): self
    {
        return new self($number, $name);
    }

    public function configure($start, ...$tail): void
    {
    }

    public function inject(?NamedDependency $first, NamedDependency $second): void
    {
    }
}
