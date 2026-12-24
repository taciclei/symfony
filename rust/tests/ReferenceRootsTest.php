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

final class ReferenceRootsTest extends TestCase
{
    public function testRepeatedReferencesFollowChangesInSharingAndCount()
    {
        [$page, $source, $emit] = $this->fixture();
        $ref = new Reference('catalog');
        $page->setArguments([$ref, $ref]);
        self::assertStringContainsString('new \Shop\Page($a, $a)', $emit());
        $source->setShared(false);
        self::assertSame(2, substr_count($emit(), 'new \ArrayObject()'));
        $source->setShared(true);
        $page->setArguments([$ref]);
        self::assertStringContainsString("new \\Shop\\Page((\$container->services['catalog']", $emit());
        $page->setArguments([$ref, $ref]);
        self::assertStringContainsString('new \Shop\Page($a, $a)', $emit());
    }

    public function testAliasAndTypedReferenceUseTheSameVariable()
    {
        [$page, , $emit, $builder] = $this->fixture();
        $builder->setAlias('source', 'catalog');
        $page->setArguments([new TypedReference('source', ArrayObject::class), new Reference('catalog')]);
        self::assertStringContainsString('new \Shop\Page($a, $a)', $emit());
        $page->setArguments([['items' => [new TypedReference('source', ArrayObject::class)]]]);
        self::assertStringContainsString("'items' => [(\$container->services['catalog']", $emit());
    }

    public function testEagerClosureAndFactoryUseTheCurrentReceiver()
    {
        [$page, , $emit] = $this->fixture();
        $ref = new Reference('catalog');
        $page->setFactory([$ref, 'getIterator']);
        self::assertStringContainsString('->getIterator()', $emit());
        $page->setClass(Closure::class)->setFactory([Closure::class, 'fromCallable']);
        $page->setArguments([[$ref, 'offsetGet']]);
        self::assertStringContainsString('->offsetGet(...)', $emit());
        $page->setArguments([$ref]);
        self::assertStringContainsString('->__invoke(...)', $emit());
    }

    public function testSetupKeepsItsOwnReferencePass()
    {
        [$page, , $emit] = $this->fixture();
        $ref = new Reference('catalog');
        $page->setArguments([$ref])->addMethodCall('configure', [new Reference('catalog')]);
        $code = $emit();
        self::assertStringContainsString('new \Shop\Page($a)', $code);
        self::assertStringContainsString('$instance->configure($a)', $code);
        $page->setMethodCalls([])->setProperty('visible', true);
        self::assertStringContainsString('$instance->visible = true', $emit());
    }

    public function testOverrideIsEvaluatedDuringTraversalAndEmission()
    {
        [$page, , $emit] = $this->fixture();
        $custom = new class('catalog') extends Reference {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return parent::__toString();
            }
        };
        $page->setArguments([$custom]);
        for ($i = 1; $i <= 3; ++$i) {
            self::assertStringContainsString("services['catalog']", $emit());
            self::assertSame(3 * $i, $custom->calls);
        }
    }

    public function testOnlyEagerClosureArgumentsAppearInTheGraph()
    {
        [, , , , $dumper] = $this->fixture();
        $walk = (new ReflectionMethod($dumper, 'getDefinitionsFromArguments'))->getClosure($dumper);
        $item = (new Definition(Closure::class, [[new Reference('catalog'), 'count']]))->setFactory([Closure::class, 'fromCallable']);
        foreach ([false, true, false] as $lazy) {
            $item->setLazy($lazy);
            $calls = [];
            $walk([$item], null, $calls);
            self::assertSame($lazy ? [] : ['catalog' => [1, 1, true]], $calls);
        }
    }

    private function fixture(): array
    {
        $builder = new ContainerBuilder();
        $source = $builder->register('catalog', ArrayObject::class)->setPublic(true);
        $page = $builder->register('page', stdClass::class)->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => false]);
        $page->setClass('Shop\Page');
        $create = (new ReflectionMethod($dumper, 'addService'))->getClosure($dumper);

        return [$page, $source, static fn () => $create('page', $page)[1], $builder, $dumper];
    }
}
