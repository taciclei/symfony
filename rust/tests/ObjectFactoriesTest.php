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
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Component\DependencyInjection\Variable;

final class ObjectFactoriesTest extends TestCase
{
    public function testAliasAndCurrentMethodFollowTheDefinition()
    {
        $emit = $this->emitter();
        $page = (new Definition('Page'))->setFactory([new Reference('shop'), 'create']);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("(\$container->services['catalog'] ??= new \\stdClass())->create()", $emit($page));
        }

        $page->setFactory([new TypedReference('catalog', 'Catalog'), 'create2'])->setArguments([2, 'enabled' => true]);
        self::assertSame("return ((\$container->services['catalog'] ??= new \\stdClass())->create2(2, enabled: true));\n", $emit($page, 'return ('));
    }

    public function testFactoryUsesTheCurrentReferenceVariable()
    {
        $emit = $this->emitter($dumper);
        $page = (new Definition('Page', [1]))->setFactory([new Reference('shop'), 'load']);
        $field = new ReflectionProperty($dumper, 'referenceVariables');
        foreach (['first', 'second'] as $name) {
            $field->setValue($dumper, ['catalog' => new Variable($name)]);
            self::assertSame('$'.$name.'->load(1)', $emit($page));
        }
        $field->setValue($dumper, []);
        self::assertSame("(\$container->services['catalog'] ??= new \\stdClass())->load(1)", $emit($page));
    }

    public function testInlineFactoryUsesObjectIdentityAndLatestMapping()
    {
        $emit = $this->emitter($dumper);
        $factory = new Definition('PageFactory');
        $storage = new SplObjectStorage();
        $storage[$factory] = new Variable('maker');
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
        $page = (new Definition('Page'))->setFactory([$factory, 'make']);
        self::assertSame('$maker->make()', $emit($page));
        $storage[$factory] = new Variable('other');
        self::assertSame('$other->make()', $emit($page));
        $page->setFactory([clone $factory, 'make']);
        self::assertSame('(new \PageFactory())->make()', $emit($page));
    }

    public function testFactoryErrorsPrecedeTheAssignedVariable()
    {
        $emit = $this->emitter($dumper);
        $factory = new Definition('PageFactory');
        $storage = new SplObjectStorage();
        $storage[$factory] = new Variable('maker');
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
        $page = (new Definition('Page'))->setFactory([$factory, 'make']);
        self::assertSame('$maker->make()', $emit($page));
        $factory->addError('missing service');
        self::assertSame("throw new RuntimeException('missing service')->make()", $emit($page));
    }

    public function testSyntheticAndContainerFactories()
    {
        $emit = $this->emitter();
        $page = (new Definition('Page'))->setFactory([new Reference('main'), 'create']);
        self::assertSame("(\$container->services['main'] ?? \$container->get('main', 1))->create()", $emit($page));
        $page->setFactory([new Reference('main', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE), 'load']);
        self::assertSame("(\$container->services['main'] ?? \$container->get('main', 4))->load()", $emit($page));
        $page->setFactory([new Reference('service_container'), 'get'])->setArguments(['cart']);
        self::assertSame("\$container->get('cart')", $emit($page));
    }

    public function testClosureFactoryPreservesFirstClassCallableSyntax()
    {
        $emit = $this->emitter();
        $closure = (new Definition(Closure::class, [new Reference('service_container')]))->setFactory([Closure::class, 'fromCallable']);
        self::assertSame('$container->__invoke(...)', $emit($closure));
        $closure->setArguments([[new Reference('service_container'), 'get']]);
        self::assertSame('$container->get(...)', $emit($closure));
    }

    public function testCustomStorageKeepsItsLookups()
    {
        $emit = $this->emitter($dumper);
        $storage = new class extends SplObjectStorage {
            public array $calls = [];

            public function offsetExists(mixed $object): bool
            {
                $this->calls[] = 'exists';

                return true;
            }

            public function offsetGet(mixed $object): mixed
            {
                $this->calls[] = 'get';

                return new Variable('custom');
            }
        };
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
        $page = (new Definition('Page'))->setFactory([new Definition('Factory'), 'create']);
        self::assertSame('$custom->create()', $emit($page));
        self::assertSame(['exists', 'exists', 'get'], $storage->calls);
    }

    public function testMethodValidationRunsBeforeAThrowingReference()
    {
        $emit = $this->emitter();
        $factory = new class('catalog') extends Reference {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;
                throw new LogicException('factory lookup');
            }
        };
        $page = (new Definition('Page'))->setFactory([$factory, 'bad-name']);
        try {
            $emit($page);
            self::fail('Missing validation exception.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('invalid factory method', $exception->getMessage());
        }
        self::assertSame(0, $factory->calls);
        $page->setFactory([$factory, 'make']);
        try {
            $emit($page);
            self::fail('Missing factory exception.');
        } catch (LogicException $exception) {
            self::assertSame('factory lookup', $exception->getMessage());
        }
        self::assertSame(1, $factory->calls);
    }

    private function emitter(?PhpDumper &$dumper = null): Closure
    {
        $builder = new ContainerBuilder();
        $builder->register('catalog', stdClass::class)->setPublic(true);
        $builder->register('main', stdClass::class)->setPublic(true)->setSynthetic(true);
        $builder->compile();
        $builder->setAlias('shop', 'catalog');
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
    }
}
