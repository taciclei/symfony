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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

final class PreloadClassesTest extends TestCase
{
    public function testOrderDuplicatesAndBinaryNames()
    {
        $inner = (new Definition('0'))->addTag('load', ['class' => '0'])->setFactory(['\\Factory\\', 'create']);
        $outer = (new Definition('\\Item\\'))->addTag('load', ['class' => "\\A\0\xff\\"])->addTag('load', ['class' => 'Item'])->setFactory($inner);
        self::assertSame(["A\0\xff", 'Item', 'Item', '0', 'Factory'], $this->classes($outer));
        $inner->setFactory(new Reference('builder'));
        self::assertSame(["A\0\xff", 'Item', 'Item', '0'], $this->classes($outer));
        self::assertSame([''], $this->classes((new Definition())->setFactory(['\\', 'make'])));
        self::assertSame(['@=A'], $this->classes((new Definition())->setFactory(['@=A', 'make'])));
    }

    public function testRawStringFactoryIsSplitOnce()
    {
        $definition = new Definition('Service');
        $factory = new ReflectionProperty(Definition::class, 'factory');
        foreach (['@=A::make' => [], 'create' => [], '::method' => [''], '\\Maker\\::make::again' => ['Maker']] as $source => $classes) {
            $factory->setValue($definition, $source);
            self::assertSame(['Service', ...$classes], $this->classes($definition));
        }
    }

    public function testOverriddenGettersAreCalledOnceInOrder()
    {
        $child = new class extends Definition {
            public array $calls = [];

            public function getTag(string $name): array
            {
                $this->calls[] = $name;
                $this->setClass('Changed');

                return [['class' => 'Attr']];
            }

            public function getClass(): ?string
            {
                $this->calls[] = 'class';
                $this->setFactory(['Maker', 'create']);

                return parent::getClass();
            }

            public function getFactory(): string|array|null
            {
                $this->calls[] = 'factory';

                return parent::getFactory();
            }
        };
        self::assertSame(['Base', 'Attr', 'Changed', 'Maker'], $this->classes((new Definition('Base'))->setFactory($child)));
        self::assertSame(['load', 'class', 'factory'], $child->calls);
    }

    public function testMissingAttributeKeepsOuterServiceId()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing attribute "class" on tag "load" for service "catalog.item".');
        $this->classes((new Definition('Base'))->setFactory((new Definition())->addTag('load', ['class' => null])));
    }

    private function classes(Definition $definition): array
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        (new ReflectionProperty($dumper, 'preloadTags'))->setValue($dumper, ['load']);

        return (new ReflectionMethod($dumper, 'getClasses'))->invoke($dumper, $definition, 'catalog.item');
    }
}
