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

final class InstanceBindingsTest extends TestCase
{
    public function testFirstExportAndNewArguments()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        $emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
        $page = new Definition('Shop\Page');
        $factory = (new Definition())->setFactory(['Shop\Store', 'load']);

        self::assertSame('new \Shop\Page()', $emit($page));
        self::assertSame("return (new \\Shop\\Page());\n", $emit($page, 'return ('));
        self::assertSame('\Shop\Store::load()', $emit($factory));
        foreach ([1, 2, 3] as $index) {
            $factory->setArguments(['page' => $index]);
            self::assertSame("return \\Shop\\Store::load(page: $index);\n", $emit($factory, 'return '));
            $page->setArguments([$index]);
            self::assertSame("new \\Shop\\Page($index)", $emit($page));
        }
    }

    public function testAliasChangesBetweenCallsAndOptionalLookup()
    {
        $builder = new ContainerBuilder();
        $builder->register('first', ArrayObject::class)->setPublic(true);
        $builder->register('second', ArrayObject::class)->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        $emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
        $factory = (new Definition())->setFactory([new TypedReference('items', ArrayObject::class), 'getIterator']);
        foreach (['first', 'second', 'first'] as $id) {
            $builder->setAlias('items', $id);
            self::assertSame("(\$container->services['$id'] ??= new \\ArrayObject())->getIterator()", $emit($factory));
        }

        $missing = new Reference('not.registered', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $page = new Definition('Shop\Page', [$missing]);
        self::assertSame('new \Shop\Page(null)', $emit($page));
        self::assertSame('new \Shop\Page(null)', $emit($page));
    }
}
