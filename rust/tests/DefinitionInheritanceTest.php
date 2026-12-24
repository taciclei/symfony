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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\OutOfBoundsException;
use Symfony\Component\DependencyInjection\Reference;

final class DefinitionInheritanceTest extends TestCase
{
    public function testAppendThenReplaceKeepsParentAndChildIntact()
    {
        $ref = new Reference('logger');
        $parent = new Definition('Widget', [null, 'original', '$value' => 'old']);
        $child = (new ChildDefinition('parent'))->setArguments([
            15 => 'appended',
            'index_2' => $ref,
            'index_0' => false,
            '$value' => 0,
            'new' => null,
        ]);
        for ($i = 0; $i < 3; ++$i) {
            $result = $this->resolve($parent, $child);
            self::assertSame([false, 'original', '$value' => 0, $ref, 'new' => null], $result->getArguments());
            self::assertSame([null, 'original', '$value' => 'old'], $parent->getArguments());
            self::assertSame('appended', $child->getArguments()[15]);
        }
    }

    public function testNumericStringKeysAppendOnlyForArguments()
    {
        $keys = ['01', '-0', '+2', '.5', ' 4.2E-2 ', "\v3\f", '2.', '5e9999', 'e3', '0x2', '1_', 'Nan', "0\0", "\xff"];
        $values = array_combine($keys, $keys);
        $child = (new ChildDefinition('parent'))->setArguments($values)->setProperties($values);
        $definition = $this->resolve(new Definition('Widget', [9 => 'base']), $child);
        $expected = [9 => 'base'];
        foreach ($keys as $key) {
            if (is_numeric($key)) {
                $expected[] = $key;
            } else {
                $expected[$key] = $key;
            }
        }
        self::assertSame($expected, $definition->getArguments());
        self::assertSame($values, $definition->getProperties());
    }

    public function testDeletedSlotsAndAppendHistory()
    {
        $arguments = ['base', 'removed', 'last'];
        unset($arguments[2]);
        $values = [10, 20, 30, 40];
        $properties = ['first' => true, 'removed' => true, 3 => 'third', 'last' => null];
        unset($values[1], $properties['removed']);
        $child = (new ChildDefinition('parent'))->setArguments($values)->setProperties($properties);
        $base = (new Definition('Widget', $arguments))->setProperty('last', false);
        $definition = $this->resolve($base, $child);
        self::assertSame([0 => 'base', 1 => 'removed', 3 => 10, 4 => 30, 5 => 40], $definition->getArguments());
        self::assertSame(['last' => null, 'first' => true, 3 => 'third'], $definition->getProperties());
        $child->setArguments($properties)->setProperties($values);
        $definition = $this->resolve(new Definition(), $child);
        self::assertSame(['first' => true, 'third', 'last' => null], $definition->getArguments());
        self::assertSame($values, $definition->getProperties());
    }

    public function testIntegerCastsOfNonCanonicalOverrides()
    {
        $base = new Definition('Widget', [-2 => null, 0 => 'a', 1 => null, 2 => 'c']);
        $child = (new ChildDefinition('parent'))->setArguments(['index_-2' => -2, 'index_' => 0, 'index_1tail' => 1, 'index_+02' => 2]);
        self::assertSame([-2 => -2, 0 => 0, 1 => 1, 2 => 2], $this->resolve($base, $child)->getArguments());
    }

    public function testFailurePreservesEarlierReferenceWrites()
    {
        $value = 'old';
        $base = new Definition('Widget', [&$value]);
        $child = (new ChildDefinition('parent'))->replaceArgument(0, 'first')->replaceArgument(99, 'missing');
        try {
            $this->resolve($base, $child);
            self::fail('Missing parent index.');
        } catch (OutOfBoundsException $e) {
            self::assertSame('Service "child": The argument "99" doesn\'t exist in class "Widget".', $e->getMessage());
        }
        self::assertSame('first', $value);
    }

    public function testPropertyReferenceAndChildValuesKeepPhpAssignmentSemantics()
    {
        $value = 'old';
        $source = 'new';
        $base = (new Definition())->setProperties(['shared' => &$value]);
        $child = (new ChildDefinition('parent'))->setArguments([&$source])->setProperties(['shared' => &$source]);
        $definition = $this->resolve($base, $child);
        $source = 'changed';
        self::assertSame('new', $value);
        self::assertSame(['new'], $definition->getArguments());
        $value = 'later';
        self::assertSame(['shared' => 'later'], $definition->getProperties());
    }

    public function testCustomChildGettersRunOnceInOrder()
    {
        $child = new class('parent') extends ChildDefinition {
            public array $events = [];

            public function getArguments(): array
            {
                $this->events[] = 'arguments';

                return ['index_0' => 'changed'];
            }

            public function getProperties(): array
            {
                $this->events[] = 'properties';

                return ['events' => $this->events];
            }
        };
        $definition = $this->resolve(new Definition('Widget', ['old']), $child);
        self::assertSame(['arguments', 'properties'], $child->events);
        self::assertSame(['changed'], $definition->getArguments());
        self::assertSame(['events' => $child->events], $definition->getProperties());
    }

    public function testFailureAfterAValidAppendDoesNotPublishThePartialDefinition()
    {
        $container = new ContainerBuilder();
        $container->register('parent', 'Widget');
        $child = (new ChildDefinition('parent'))->addArgument('first')->replaceArgument(1, null);
        $container->setDefinition('child', $child);
        try {
            (new ResolveChildDefinitionsPass())->process($container);
            self::fail('Missing position.');
        } catch (OutOfBoundsException $e) {
            self::assertStringContainsString('The argument "1"', $e->getMessage());
        }
        self::assertSame($child, $container->getDefinition('child'));
        self::assertSame([], $container->getDefinition('parent')->getArguments());
    }

    public function testMultipleGenerationsKeepObjectIdentityAndReleaseCycles()
    {
        $payload = new stdClass();
        $payload->back = $payload;
        $weak = WeakReference::create($payload);
        $container = new ContainerBuilder();
        $container->setDefinition('leaf', (new ChildDefinition('middle'))->replaceArgument(1, $payload)->setProperty('p', $payload));
        $container->setDefinition('middle', (new ChildDefinition('base'))->replaceArgument(0, 'first')->addArgument('second'));
        $container->register('base', 'Widget')->setArguments([null]);
        (new ResolveChildDefinitionsPass())->process($container);
        self::assertSame(['first', $payload], $container->getDefinition('leaf')->getArguments());
        self::assertSame(['first', 'second'], $container->getDefinition('middle')->getArguments());
        self::assertSame(['p' => $payload], $container->getDefinition('leaf')->getProperties());
        unset($container, $payload);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    private function resolve(Definition $parent, ChildDefinition $child): Definition
    {
        $container = new ContainerBuilder();
        $container->setDefinition('parent', $parent);
        $container->setDefinition('child', $child);
        (new ResolveChildDefinitionsPass())->process($container);

        return $container->getDefinition('child');
    }
}
