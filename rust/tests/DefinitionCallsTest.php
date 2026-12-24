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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class DefinitionCallsTest extends TestCase
{
    public function testCallsRebuildKeysCursorsAndOptionalCloneFlag()
    {
        $definition = new ChildDefinition('parent');
        $arguments = ['first', 'second'];
        next($arguments);
        $row = ['set', $arguments, false];
        unset($row[2]);
        next($row);
        $calls = [$row, ['add', [], false], ['copy', [], true, 'unused'], ['skip', [], null], ['gone', []]];
        unset($calls[4]);
        next($calls);

        self::assertSame($definition, $definition->setMethodCalls(calls: $calls));
        $result = $definition->getMethodCalls();
        self::assertSame([['set', $arguments], ['add', []], ['copy', [], true], ['skip', []]], $result);
        self::assertSame(0, key($result));
        self::assertSame(0, key($result[0]));
        self::assertSame(1, key($result[0][1]));
        self::assertSame(1, key($calls));
        self::assertSame(1, key($calls[0]));
        $result[0][] = true;
        self::assertSame(2, array_key_last($result[0]));
        $definition->addMethodCall('last');
        self::assertSame(4, array_key_last($definition->getMethodCalls()));
    }

    public function testSparseDuplicateRemovalKeepsOtherNamesAndClone()
    {
        $definition = new Definition();
        $method = "call\0\xff";
        $calls = [[$method, []], ['pre'.$method, []], ['gap', []], ["Call\0\xff", []], [$method, [], true]];
        $definition->setMethodCalls($calls);
        $clone = clone $definition;
        $snapshot = $definition->getMethodCalls();

        self::assertTrue($definition->hasMethodCall(method: $method));
        self::assertSame($definition, $definition->removeMethodCall('gap')->removeMethodCall(method: $method));
        self::assertFalse($definition->hasMethodCall($method));
        self::assertTrue($definition->hasMethodCall('pre'.$method));
        self::assertSame([1 => $calls[1], 3 => $calls[3]], $definition->getMethodCalls());
        $definition->addMethodCall('tail');
        self::assertSame([1, 3, 5], array_keys($definition->getMethodCalls()));
        self::assertSame($calls, $clone->getMethodCalls());
        self::assertSame($calls, $snapshot);
    }

    public function testValuesDetachAtRowBoundaryAndPreserveNestedReferences()
    {
        $name = 'before';
        $value = 1;
        $object = new stdClass();
        $args = [&$value, $object];
        $flag = true;
        $row = [&$name, &$args, &$flag];
        $definition = new Definition();
        $definition->setMethodCalls([&$row]);
        $name = 'after';
        $value = 42;
        $args = [];
        $flag = false;

        self::assertSame([['before', [42, $object], true]], $definition->getMethodCalls());
        self::assertTrue($definition->hasMethodCall('before'));
        self::assertFalse($definition->hasMethodCall('after'));
        $value = 43;
        self::assertSame(43, $definition->getMethodCalls()[0][1][0]);
    }

    public function testOverriddenAdderReceivesEveryCallInOrder()
    {
        $definition = new class extends Definition {
            public array $log = [];

            public function addMethodCall(string $method, array $arguments = [], bool $returnsClone = false): static
            {
                $this->log[] = [count($this->getMethodCalls()), $method, $returnsClone, func_num_args()];

                return parent::addMethodCall('custom.'.$method, $arguments, $returnsClone);
            }
        };
        $definition->setMethodCalls([['x', []], ['y', [1], true]]);
        self::assertSame([[0, 'x', false, 3], [1, 'y', true, 3]], $definition->log);
        self::assertSame([['custom.x', []], ['custom.y', [1], true]], $definition->getMethodCalls());
    }

    public function testInvalidNameLeavesEarlierCallsInstalled()
    {
        $definition = new Definition();
        foreach (['', '0'] as $name) {
            $definition->addMethodCall('discard');
            try {
                $definition->setMethodCalls([['first', []], [$name, []], ['never', []]]);
                self::fail('Expected a rejected method name.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('Method name cannot be empty.', $e->getMessage());
            }
            self::assertSame([['first', []]], $definition->getMethodCalls());
        }
    }

    public function testRemovalRetriesOriginalListForArrayAccess()
    {
        $row = new class(['other', []]) extends ArrayObject {
            public array $reads = [];

            public function offsetGet(mixed $key): mixed
            {
                $this->reads[] = $key;

                return parent::offsetGet($key);
            }
        };
        $definition = new Definition();
        (new ReflectionProperty(Definition::class, 'calls'))->setValue($definition, [['drop', []], $row, ['drop', []]]);
        self::assertTrue($definition->hasMethodCall('drop'));
        self::assertSame([], $row->reads);
        $definition->removeMethodCall('drop');
        self::assertSame([0], $row->reads);
        self::assertSame([1 => $row], $definition->getMethodCalls());
        self::assertTrue($definition->hasMethodCall('other'));
        self::assertSame([0, 0], $row->reads);
    }

    public function testReplacingCallsKeepsMutationsFromAnArgumentDestructor()
    {
        $definition = new Definition();
        $argument = new class($definition) {
            public function __construct(private Definition $definition)
            {
            }

            public function __destruct()
            {
                $this->definition->addMethodCall('released');
            }
        };
        $weak = WeakReference::create($argument);
        $definition->setMethodCalls([['discard', [$argument]]]);
        unset($argument);
        self::assertNotNull($weak->get());
        $definition->setMethodCalls([['new', []]]);
        self::assertNull($weak->get());
        self::assertSame([['released', []], ['new', []]], $definition->getMethodCalls());
    }
}
