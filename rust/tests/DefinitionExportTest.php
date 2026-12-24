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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\ArgumentTrait;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class DefinitionExportTest extends TestCase
{
    public function testSharingIsTheOnlyInvertedDefinitionField()
    {
        self::assertSame([], (new Definition())->__serialize());
        $definition = (new Definition('test'))->setShared(false)->setLazy(true);
        $fields = [
            'class' => 'test',
            'shared' => false,
            'lazy' => true,
            'changes' => ['class' => true, 'shared' => true, 'lazy' => true],
        ];
        self::assertSame($fields, $definition->__serialize());
        $definition->setShared(true);
        unset($fields['shared']);
        self::assertSame($fields, $definition->__serialize());
        self::assertSame(['parent' => 'base'], (new ChildDefinition('base'))->__serialize());
    }

    public function testReferenceRetainsNonDefaultBehaviorAndTypedNulls()
    {
        foreach ([0, 1, 2, 3, 4, -1] as $mode) {
            $ref = new Reference("a\0\xff", $mode);
            $fields = ['id' => "a\0\xff"];
            if (ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE !== $mode) {
                $fields['invalidBehavior'] = $mode;
            }
            self::assertSame($fields, $ref->__serialize());
            $copy = unserialize(serialize($ref));
            self::assertSame($mode, $copy->getInvalidBehavior());
            self::assertSame($fields, $copy->__serialize());
        }
        self::assertSame(['id' => 'id', 'name' => null, 'type' => 'type', 'attributes' => []], (new TypedReference('id', 'type'))->__serialize());
    }

    public function testAliasesSkipAllFalseValuesBeforeAndAfterPublicFields()
    {
        foreach (['0', '', 'ordinary', '0', ''] as $id) {
            $alias = new Alias($id);
            $fields = $id ? ['id' => $id] : [];
            self::assertSame($fields, $alias->__serialize());
            self::assertSame(['public' => true] + $fields, $alias->setPublic(true)->__serialize());
            self::assertSame($fields, $alias->setPublic(false)->__serialize());
        }
    }

    public function testArgumentFieldsOmitOnlyNull()
    {
        self::assertSame(['text' => '', 'context' => ''], (new AbstractArgument())->__serialize());
        self::assertSame(['values' => []], (new IteratorArgument([]))->__serialize());
        self::assertSame(['value' => false, 'used' => true, 'type' => 0], (new BoundArgument(false, false))->__serialize());
        self::assertSame(['default' => false, 'value' => 'APP', 'stringable' => false], (new EnvClosureArgument('APP', false))->__serialize());
        $proxy = new class {
            use ArgumentTrait;

            private string $pending;
            protected ?string $omitted = null;
            public array $data = [];
        };
        self::assertSame(['data' => []], $proxy->__serialize());
        self::assertSame(['data' => []], $proxy->__serialize());
    }

    public function testShadowedFieldsOverwriteInPlaceAndDetachOuterReferences()
    {
        $reference = new class('parent', 0) extends Reference {
            private string $id = "child\0\xff";
            private int $invalidBehavior = 1;
            protected mixed $later = null;
            public mixed $field;
        };
        $value = 'before';
        $reference->field = &$value;
        $fields = $reference->__serialize();
        $value = 'after';
        self::assertSame(['id' => "child\0\xff", 'invalidBehavior' => 0, 'later' => null, 'field' => 'before'], $fields);
        self::assertNull(ReflectionReference::fromArrayElement($fields, 'field'));
        self::assertSame('after', $reference->__serialize()['field']);
    }

    public function testObjectsAndCyclesRemainVisibleToZend()
    {
        $definition = new Definition();
        $reference = new Reference('svc');
        $definition->addArgument($reference)->addArgument($definition);
        $fields = $definition->__serialize();
        self::assertSame($reference, $fields['arguments'][0]);
        self::assertSame($definition, $fields['arguments'][1]);
        $weak = WeakReference::create($definition);
        unset($fields, $definition);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    public function testGraphRoundTripRetainsObjectIdentity()
    {
        $reference = new Reference('service');
        $graph = [new Definition('Client', [$reference]), new ServiceClosureArgument($reference), $reference];
        $bytes = serialize($graph);
        [$definition, $argument, $copy] = unserialize($bytes);
        self::assertSame($copy, $definition->getArgument(0));
        self::assertSame($copy, $argument->getValues()[0]);
        self::assertSame($bytes, serialize([$definition, $argument, $copy]));
    }

    public function testLocatorIdMatchesTheReferenceCompiler()
    {
        $container = new ContainerBuilder();
        $map = ['one' => new Reference('a'), 'two' => new Reference('b', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)];
        $id = (string) ServiceLocatorTagPass::register($container, $map);
        self::assertSame('.service_locator.8GFqhVm', $id);
        $first = $container->getDefinition($id);
        self::assertSame($id, (string) ServiceLocatorTagPass::register($container, $map));
        self::assertSame($first, $container->getDefinition($id));
    }
}
