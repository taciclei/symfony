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
use Symfony\Component\DependencyInjection\Variable;

final class InstanceExpressionsTest extends TestCase
{
    public function testConstructorKeepsReturnPrefixAndNamedArguments()
    {
        $emit = $this->emitter();
        $definition = new Definition('\Shop\Page', [1, 'active' => true]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("return (new \\Shop\\Page(1, active: true));\n", $emit($definition, 'return ('));
        }
        $definition->setArguments([]);
        self::assertSame('new \Shop\Page()', $emit($definition));
    }

    public function testStaticFactoryReadsTheCurrentClassAndMethod()
    {
        $emit = $this->emitter();
        $definition = (new Definition('Page', [4]))->setFactory(['Shop\Store', 'build']);
        self::assertSame('\Shop\Store::build(4)', $emit($definition));
        self::assertSame('\Shop\Store::build(4)', $emit($definition));
        $definition->setFactory(['Shop\Store', 'other2'])->setArguments([]);
        self::assertSame('\Shop\Store::other2()', $emit($definition));
        $definition->setFactory(['Shop\Catalog', 'create']);
        self::assertSame('\Shop\Catalog::create()', $emit($definition));
    }

    public function testInvalidFactoryStillThrowsAfterSuccessfulUse()
    {
        $emit = $this->emitter();
        $definition = (new Definition('Page', [4]))->setFactory(['Cart', 'create']);
        $emit($definition);
        $definition->setFactory(['Cart', '2bad']);
        $this->expectException(Symfony\Component\DependencyInjection\Exception\RuntimeException::class);
        $this->expectExceptionMessage('invalid factory method (2bad)');
        $emit($definition);
    }

    public function testInterpolatedClassIsResolvedAtEachUse()
    {
        $emit = $this->emitter();
        $definition = new Definition('%color%', ['%color%']);
        self::assertSame("new \\blue('blue')", $emit($definition));
        self::assertSame("new \\blue('blue')", $emit($definition));
    }

    public function testDefinitionVariableUsesIdentityAndCurrentScope()
    {
        $emit = $this->emitter($dumper);
        $item = new Definition('Line');
        $storage = new SplObjectStorage();
        $storage[$item] = new Variable('first');
        $field = new ReflectionProperty($dumper, 'definitionVariables');
        $field->setValue($dumper, $storage);
        $page = new Definition('Page', [[1, $item, clone $item]]);
        self::assertSame('new \Page([1, $first, new \Line()])', $emit($page));
        $page->setArguments([[1, $item]]);
        self::assertSame('new \Page([1, $first])', $emit($page));
        $storage[$item] = new Variable('next');
        self::assertSame('new \Page([1, $next])', $emit($page));
        $field->setValue($dumper, null);
        self::assertSame('new \Page([1, new \Line()])', $emit($page));
    }

    public function testErrorsTakePrecedenceOverPreviouslyAllocatedVariables()
    {
        $emit = $this->emitter($dumper);
        $item = new Definition('Line');
        $storage = new SplObjectStorage();
        $storage[$item] = new Variable('line');
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
        $page = new Definition('Page', [$item]);
        self::assertSame('new \Page($line)', $emit($page));
        $item->addError('bad item');
        self::assertSame("new \\Page(throw new RuntimeException('bad item'))", $emit($page));
    }

    public function testStorageOverrideRunsOnceForEveryDefinition()
    {
        $emit = $this->emitter($dumper);
        $item = new Definition('Line');
        $storage = new class extends SplObjectStorage {
            public int $calls = 0;

            public function offsetExists(mixed $object): bool
            {
                ++$this->calls;

                return parent::offsetExists($object);
            }
        };
        $storage[$item] = new Variable('line');
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
        $page = new Definition('Page', [$item, $item]);
        self::assertSame('new \Page($line, $line)', $emit($page));
        self::assertSame(2, $storage->calls);
    }

    public function testFactoryCanChangeTheDefinitionAfterArgumentRendering()
    {
        $emit = $this->emitter();
        $definition = new class('Page', [1]) extends Definition {
            public int $calls = 0;

            public function getFactory(): string|array|null
            {
                $this->setClass('Page'.++$this->calls);

                return null;
            }
        };
        self::assertSame('new \Page1(1)', $emit($definition));
        self::assertSame('new \Page2(1)', $emit($definition));
    }

    private function emitter(?PhpDumper &$dumper = null, ?ContainerBuilder &$builder = null): Closure
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('color', 'blue');
        $builder->setParameter('sizes', [3, 2, 1]);
        $builder->register('catalog', stdClass::class)->setPublic(true);
        $builder->register('main', stdClass::class)->setPublic(true)->setSynthetic(true);
        $builder->register('page', stdClass::class)->setPublic(true)->setProperty('value', 1);
        $builder->compile();
        $builder->setAlias('shop', 'catalog');
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
    }
}
