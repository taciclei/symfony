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
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveFactoryClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class FactoryClassTest extends TestCase
{
    public function testOnlyAnExplicitNullTargetUsesTheClass()
    {
        $builder = new ContainerBuilder();
        $pass = new ResolveFactoryClassPass();
        $definition = $builder->register('shop');
        foreach (['', '0', "A\0\xff", 'Store'] as $class) {
            $definition->setClass($class)->setFactory([null, 'create'])->setChanges([]);
            $pass->process($builder);
            self::assertSame([$class, 'create'], $definition->getFactory());
            self::assertSame(['factory' => true], $definition->getChanges());

            $definition->setFactory([$class, 'make'])->setClass(null);
            $pass->process($builder);
            self::assertSame([$class, 'make'], $definition->getFactory());
        }
    }

    public function testReferenceReceiversAndRepeatedPasses()
    {
        $builder = new ContainerBuilder();
        $receiver = new TypedReference('factory', 'Factory');
        $arg = new Reference('shop');
        $item = $builder->register('item')->setFactory([$receiver, 'create'])->setConfigurator([$arg, 'configure']);
        $item->setArguments([['key' => [$arg, 3]]])->setProperties(['link' => $receiver])->addMethodCall('configure', [$arg], true);
        $pass = new ResolveFactoryClassPass();
        $pass->process($builder);
        self::assertSame([$receiver, 'create'], $item->getFactory());
        self::assertSame([$arg, 'configure'], $item->getConfigurator());
        self::assertSame([['key' => [$arg, 3]]], $item->getArguments());
        self::assertSame(['link' => $receiver], $item->getProperties());
        self::assertSame([['configure', [$arg], true]], $item->getMethodCalls());

        $item->setClass('NewItem')->setFactory([null, 'open']);
        $pass->process($builder);
        self::assertSame(['NewItem', 'open'], $item->getFactory());
    }

    public function testOnlyRootDefinitionsCanBeExcluded()
    {
        $builder = new ContainerBuilder();
        $hidden = $builder->register('hidden')->addTag('container.excluded')->setFactory([null, 'skip']);
        $child = (new ChildDefinition('base'))->setClass('Nested')->setFactory([null, 'new'])->addTag('container.excluded');
        $builder->register('parent')->setProperty('child', [$child]);

        (new ResolveFactoryClassPass())->process($builder);
        self::assertSame([null, 'skip'], $hidden->getFactory());
        self::assertSame(['Nested', 'new'], $child->getFactory());
    }

    public function testFailureKeepsTheOuterFactoryAndStopsAtTheFirstNestedDefinition()
    {
        $builder = new ContainerBuilder();
        $broken = (new Definition())->setFactory([null, 'make']);
        $later = (new Definition('Later'))->setFactory([null, 'make']);
        $outer = $builder->register('controller', 'Shop')->setFactory([null, 'open'])->setArguments([['broken' => $broken, $later]]);
        $pass = new ResolveFactoryClassPass();
        try {
            $pass->process($builder);
            self::fail('Expected an exception for an unnamed factory.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('The "controller" service is defined to be created by a factory', $e->getMessage());
        }
        self::assertSame(['Shop', 'open'], $outer->getFactory());
        self::assertSame([null, 'make'], $later->getFactory());
        $broken->setClass('Recovered');
        $pass->process($builder);
        self::assertSame(['Recovered', 'make'], $broken->getFactory());
        self::assertSame(['Later', 'make'], $later->getFactory());
    }

    public function testNestedCallbacksSeeTheUpdatedFactoryAndCanChangeLaterFields()
    {
        $builder = new ContainerBuilder();
        $item = $builder->register('item', 'Shop')->setFactory([null, 'create']);
        $nested = (new Definition('Nested'))->setFactory([null, 'load']);
        $argument = new class($item, $nested) implements ArgumentInterface {
            public array $trace = [];

            public function __construct(private Definition $item, private Definition $nested)
            {
            }

            public function getValues(): array
            {
                $this->trace[] = $this->item->getFactory();

                return [$this->nested];
            }

            public function setValues(array $values): void
            {
                $this->trace[] = $values[0]->getFactory();
                $this->item->setConfigurator([(new Definition('Config'))->setFactory([null, 'create']), 'apply']);
            }
        };
        $item->setArguments([[$argument]]);

        (new ResolveFactoryClassPass())->process($builder);
        self::assertSame([['Shop', 'create'], ['Nested', 'load']], $argument->trace);
        self::assertSame(['Config', 'create'], $item->getConfigurator()[0]->getFactory());
    }

    public function testFactoryHoldsReferencesAndKeepsItsCursor()
    {
        $builder = new ContainerBuilder();
        $target = null;
        $method = 'make';
        $factory = [&$target, &$method, 'extra' => 1];
        next($factory);
        $item = $builder->register('ref', 'Product')->setFactory($factory);
        (new ResolveFactoryClassPass())->process($builder);

        self::assertSame('Product', $target);
        $method = 'replace';
        self::assertSame(['Product', 'replace', 'extra' => 1], $item->getFactory());
        self::assertSame(1, key($item->getFactory()));
    }

    public function testSparseMethodCallsAreRebuilt()
    {
        $builder = new ContainerBuilder();
        $item = $builder->register('item', 'Item')->setFactory([null, 'create']);
        $item->addMethodCall('drop')->addMethodCall('keep')->removeMethodCall('drop');
        $nested = (new Definition('Nested'))->setFactory([null, 'wrap']);
        $item->addMethodCall('append', [$nested]);

        (new ResolveFactoryClassPass())->process($builder);
        self::assertSame([['keep', []], ['append', [$nested]]], $item->getMethodCalls());
        self::assertSame(['Nested', 'wrap'], $nested->getFactory());
        $item->removeMethodCall('keep')->removeMethodCall('append');
        (new ResolveFactoryClassPass())->process($builder);
        self::assertSame([['last', []]], $item->addMethodCall('last')->getMethodCalls());
    }

    public function testFactoryGettersAndSettersRemainObservable()
    {
        $builder = new ContainerBuilder();
        $item = new class('Widget') extends Definition {
            public array $events = [];

            public function getFactory(): string|array|null
            {
                $this->events[] = 'get';

                return parent::getFactory();
            }

            public function setFactory(string|array|Definition|Reference|null $factory): static
            {
                $this->events[] = $factory;

                return parent::setFactory($factory);
            }
        };
        $builder->setDefinition('widget', $item->setFactory([null, 'create']));
        $item->events = [];
        (new ResolveFactoryClassPass())->process($builder);

        self::assertSame(['get', ['Widget', 'create'], 'get', ['Widget', 'create']], $item->events);
    }

    public function testCustomPassCanReplaceFactoryReceiver()
    {
        $builder = new ContainerBuilder();
        $item = $builder->register('item')->setFactory([new Reference('old'), 'create']);
        $pass = new class extends ResolveFactoryClassPass {
            protected function processValue(mixed $value, bool $isRoot = false): mixed
            {
                return $value instanceof Reference ? new Reference('new') : parent::processValue($value, $isRoot);
            }
        };
        $pass->process($builder);
        self::assertSame('new', (string) $item->getFactory()[0]);
    }

    public function testMissingOffsetWarnsAndAppendsTheClass()
    {
        $builder = new ContainerBuilder();
        $item = $builder->register('item', 'Shop')->setFactory([1 => 'create']);
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = [$level, $message];

            return true;
        });
        try {
            (new ResolveFactoryClassPass())->process($builder);
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Undefined array key 0']], $messages);
        self::assertSame([1 => 'create', 0 => 'Shop'], $item->getFactory());
    }
}
