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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class ListedServiceIdsTest extends TestCase
{
    public function testRuntimeKeepsThePositionOfTheFirstKeyAcrossMaps()
    {
        $container = $this->populate(new Container());

        $this->assertSame([0 => 'service_container', 1 => 'foo', 4 => 'last', 5 => 'a', 7 => 'b', 9 => 's'], $container->getServiceIds());
        $ids = $container->getServiceIds();
        $ids[] = 'end';
        $this->assertSame(10, array_key_last($ids));
    }

    public function testBuilderRenumbersParentGapsBeforeItsOwnDeduplication()
    {
        $builder = new ContainerBuilder();
        $builder->register('foo');
        $builder->setAlias('a', 'foo');
        $this->populate($builder);

        $expected = [0 => 'service_container', 1 => 'foo', 2 => 'a', 5 => 'last', 7 => 'b', 8 => 's'];
        $this->assertSame($expected, $builder->getServiceIds());
        $ids = $builder->getServiceIds();
        $this->assertSame($expected, $ids);
        $ids[] = 'end';
        $this->assertSame(9, array_key_last($ids));
        $this->assertSame([0 => 'service_container', 1 => 'foo', 4 => 'last', 5 => 'a', 7 => 'b', 9 => 's'], (new ReflectionMethod(Container::class, 'getServiceIds'))->invoke($builder));
    }

    public function testBuilderCanMoveOrDropTheBuiltInDefinition()
    {
        $builder = new ContainerBuilder();
        $builder->setDefinitions(['user' => new Definition()]);
        $builder->setAlias('link', 'user');
        $this->assertSame(['user', 'link', 'service_container'], $builder->getServiceIds());

        $builder->register('service_container');
        $builder->set('other', new stdClass());
        $this->assertSame([0 => 'user', 1 => 'service_container', 2 => 'link', 4 => 'other'], $builder->getServiceIds());
        $builder->set('other', null);
        $ids = $builder->getServiceIds();
        $ids[] = 'end';
        $this->assertSame(['user', 'service_container', 'link', 'end'], $ids);
    }

    public function testNumericAndBinaryKeysRetainTheirExactSpelling()
    {
        $container = new Container();
        $keys = [0, '01', -7, '-0', \PHP_INT_MIN, \PHP_INT_MAX, '', 'A', 'a', "\xff", "a\0b"];
        foreach ($keys as $key) {
            $container->set((string) $key, new stdClass());
        }
        $expected = array_merge(['service_container'], array_map('strval', $keys));
        $this->assertSame($expected, $container->getServiceIds());
        $this->assertSame($expected, $container->getServiceIds());
    }

    public function testServiceValuesAreNeverReadOrRetained()
    {
        $container = new Container();
        $service = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
            throw new LogicException('Enumeration initialized a service.');
        });
        $weak = WeakReference::create($service);
        $container->set('first', $service);
        unset($service);
        $snapshot = $container->getServiceIds();
        $container->set('first', null);
        $this->assertNull($weak->get());
        $this->assertSame(['service_container', 'first'], $snapshot);
        $this->assertSame(['service_container'], $container->getServiceIds());
    }

    public function testOverriddenDefinitionsMayChangeTheFollowingAliasMap()
    {
        $builder = new class extends ContainerBuilder {
            public int $reads = 0;

            public function getDefinitions(): array
            {
                $this->setAlias('late.'.++$this->reads, 'extra');

                return ['extra' => new Definition()] + parent::getDefinitions();
            }
        };
        $this->assertSame(['extra', 'service_container', 'late.1'], $builder->getServiceIds());
        $this->assertSame(['extra', 'service_container', 'late.1', 'late.2'], $builder->getServiceIds());
    }

    public function testRuntimeReadsHookedPropertiesExactlyOnce()
    {
        $container = new class extends Container {
            public int $reads = 0;
            protected array $services = [] {
                get {
                    return ['hook.'.++$this->reads => new stdClass()] + $this->services;
                }
            }
        };
        $this->assertSame(['service_container', 'hook.1'], $container->getServiceIds());
        $this->assertSame(['service_container', 'hook.2'], $container->getServiceIds());
    }

    private function populate(Container $container): Container
    {
        foreach ([
            'fileMap' => ['foo' => 'first', 'service_container' => 'root'],
            'methodMap' => ['foo' => 'second', 'last' => 'third'],
            'aliases' => ['a' => 'foo', 'last' => 'foo', 'b' => 'foo'],
            'services' => ['b' => new stdClass(), 's' => new stdClass()],
        ] as $property => $values) {
            (new ReflectionProperty(Container::class, $property))->setValue($container, $values);
        }

        return $container;
    }
}
