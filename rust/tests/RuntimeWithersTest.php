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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;

final class RuntimeWithersTest extends TestCase
{
    public function testOnlyTheFinalReplacementIsShared()
    {
        $builder = new ContainerBuilder();
        $builder->register('item', RuntimeWitherItem::class)
            ->addMethodCall('withLabel', ['first'], true)
            ->addMethodCall('observe', [new Reference('service_container')])
            ->addMethodCall('withLabel', ['second'], true)
            ->addMethodCall('observe', [new Reference('service_container')])
            ->addMethodCall('link', [new Reference('item')]);

        $item = $builder->get('item');
        self::assertSame(['first', false, 'second', true], $item->events);
        self::assertSame($item, $item->link);
        self::assertSame($item, $builder->get('item'));
    }

    public function testRemovedMethodLeavesAHoleBeforeTheReplacement()
    {
        $builder = new ContainerBuilder();
        $builder->register('item', RuntimeWitherItem::class)
            ->addMethodCall('record', [0])
            ->addMethodCall('discard')
            ->addMethodCall('withLabel', ['last'], true)
            ->addMethodCall('link', [new Reference('item')])
            ->removeMethodCall('discard');

        $item = $builder->get('item');
        self::assertSame([0, 'last'], $item->events);
        self::assertSame($item, $item->link);
    }

    public function testAnOmittedWitherStillPublishesThePreviousInstance()
    {
        $builder = new ContainerBuilder();
        $builder->register('item', RuntimeWitherItem::class)
            ->addMethodCall('withLabel', ['kept'], true)
            ->addMethodCall('withLabel', [new Reference('missing', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)], true)
            ->addMethodCall('link', [new Reference('item')]);

        $item = $builder->get('item');
        self::assertSame(['kept'], $item->events);
        self::assertSame($item, $item->link);
        self::assertSame($item, $builder->get('item'));
    }

    public function testEachMethodListIsReadAtItsOriginalPosition()
    {
        $definition = new class(RuntimeWitherItem::class) extends Definition {
            public int $reads = 0;

            public function getMethodCalls(): array
            {
                return [
                    -9 => ['withLabel', [1 === ++$this->reads ? 'old' : 'new'], true],
                    '007' => ['link', [new Reference('item')]],
                ];
            }
        };
        $builder = new ContainerBuilder();
        $builder->setDefinition('item', $definition);

        $item = $builder->get('item');
        self::assertSame(2, $definition->reads);
        self::assertSame(['new'], $item->events);
        self::assertSame($item, $item->link);
    }

    public function testTheLastRowOutlivesTheFirstList()
    {
        $log = new ArrayObject();
        $definition = new class($log) extends Definition {
            private bool $second = false;

            public function __construct(private ArrayObject $log)
            {
                parent::__construct(RuntimeWitherItem::class);
            }

            public function getMethodCalls(): array
            {
                if ($this->second) {
                    $this->log[] = 'read';

                    return [['record', [1]]];
                }
                $this->second = true;

                return [['record', [new RuntimeWitherArgument($this->log, 'first')]], ['record', [new RuntimeWitherArgument($this->log, 'last')]]];
            }
        };
        $builder = new ContainerBuilder();
        $builder->setDefinition('item', $definition);
        self::assertSame([1], $builder->get('item')->events);
        self::assertSame(['first', 'read', 'last'], $log->getArrayCopy());
    }

    public function testFailureDuringInspectionReleasesTheListBeforeTheService()
    {
        $log = new ArrayObject();
        $definition = new class($log) extends Definition {
            public function __construct(private ArrayObject $log)
            {
                parent::__construct(RuntimeWitherArgument::class, [$log, 'service']);
            }

            public function getMethodCalls(): array
            {
                return [
                    new RuntimeWitherRow($this->log, 'first'),
                    new RuntimeWitherRow($this->log, 'broken'),
                    new RuntimeWitherRow($this->log, 'last'),
                ];
            }
        };
        $builder = new ContainerBuilder();
        $builder->setDefinition('item', $definition);
        try {
            $builder->get('item');
            self::fail('Reading the second flag should have failed.');
        } catch (RuntimeException $e) {
            self::assertSame('broken', $e->getMessage());
            unset($e);
        }
        self::assertSame(['first', 'last', 'service', 'broken'], $log->getArrayCopy());
    }

    public function testASetterFailureEvictsTheFinalCloneBeforeRetry()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register('item', RuntimeWitherItem::class)
            ->addMethodCall('withLabel', ['ready'], true)
            ->addMethodCall('fail', ['failure']);
        try {
            $builder->get('item');
            self::fail('The setter should have failed.');
        } catch (RuntimeException $e) {
            self::assertSame('failure', $e->getMessage());
        }
        self::assertFalse($builder->initialized('item'));
        $definition->removeMethodCall('fail');
        $item = $builder->get('item');
        self::assertSame(['ready'], $item->events);
        self::assertSame($item, $builder->get('item'));
    }

    public function testSettersResolveLiveParametersAndUnescapePercentSigns()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('label', 'before');
        $builder->register('item', RuntimeWitherItem::class)
            ->addMethodCall('record', ['one'])
            ->addMethodCall('record', ['two'])
            ->addMethodCall('record', ['%label%'])
            ->addMethodCall('rename', [new Reference('service_container')])
            ->addMethodCall('record', ['%label%'])
            ->addMethodCall('record', ['100%%'])
            ->addMethodCall('record', [['label' => '%label%']])
            ->addMethodCall('record', ['value' => 'named']);

        self::assertSame(['one', 'two', 'before', 'after', '100%', ['label' => 'after'], 'named'], $builder->get('item')->events);
    }

    public function testLiteralArgumentsRespectCustomParameterBags()
    {
        $bag = new class extends ParameterBag {
            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                return is_int($value) ? $value + 10 : parent::resolveValue($value, $resolving);
            }
        };
        $builder = new ContainerBuilder($bag);
        $builder->register('item', RuntimeWitherItem::class)
            ->addMethodCall('record', [1])
            ->addMethodCall('record', [2]);

        self::assertSame([11, 12], $builder->get('item')->events);
    }

    public function testByReferenceArgumentsDoNotMutateTheDefinition()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register('item', RuntimeWitherItem::class)
            ->setShared(false)
            ->addMethodCall('record', [0])
            ->addMethodCall('increment', [1]);
        self::assertSame([0, 2], $builder->get('item')->events);
        self::assertSame([0, 2], $builder->get('item')->events);
        self::assertSame([1], $definition->getMethodCalls()[1][1]);
    }
}

final class RuntimeWitherArgument
{
    public function __construct(private ArrayObject $log, private string $name)
    {
    }

    public function __destruct()
    {
        $this->log[] = $this->name;
    }
}

final class RuntimeWitherRow extends ArrayObject
{
    public function __construct(private ArrayObject $log, private string $name)
    {
        parent::__construct();
    }

    public function offsetExists(mixed $key): bool
    {
        if ('broken' === $this->name) {
            throw new RuntimeException($this->name);
        }

        return false;
    }

    public function __destruct()
    {
        $this->log[] = $this->name;
    }
}

final class RuntimeWitherItem
{
    public array $events = [];
    public self $link;

    public function withLabel(string $label): self
    {
        $clone = clone $this;
        $clone->events[] = $label;

        return $clone;
    }

    public function observe(ContainerBuilder $builder): void
    {
        $this->events[] = $builder->initialized('item');
    }

    public function record(mixed $value): void
    {
        $this->events[] = $value;
    }

    public function increment(int &$value): void
    {
        $this->events[] = ++$value;
    }

    public function link(self $value): void
    {
        $this->link = $value;
    }

    public function rename(ContainerBuilder $builder): void
    {
        $builder->setParameter('label', 'after');
    }

    public function fail(string $message): void
    {
        throw new RuntimeException($message);
    }
}
