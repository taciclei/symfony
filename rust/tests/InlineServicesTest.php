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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\InlineServiceDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;

final class InlineServicesTest extends TestCase
{
    public function testSharedOwnerWithRepeatedUsesAndServiceFactory()
    {
        foreach ([false, true] as $factory) {
            $builder = new ContainerBuilder();
            $builder->register('maker')->setPublic(true);
            $service = $builder->register('target');
            if ($factory) {
                $service->setFactory([new Reference('maker'), 'create']);
            }
            $root = $builder->register('002')->setPublic(true)->setArguments([$ref = new Reference('target'), $ref]);

            (new InlineServiceDefinitionsPass(new AnalyzeServiceReferencesPass()))->process($builder);

            self::assertSame($factory, $builder->hasDefinition('target'));
            self::assertSame($factory ? $ref : $service, $root->getArgument(0));
            self::assertSame($root->getArgument(0), $root->getArgument(1));
        }
    }

    public function testDeferredConsumersStopAtTheirOriginalPosition()
    {
        foreach ([false, true] as $shared) {
            foreach ([false, true] as $weak) {
                $builder = new ContainerBuilder();
                $service = $builder->register('target')->setShared($shared);
                $graph = $builder->getCompiler()->getServiceReferenceGraph();
                $root = $builder->register('-1')->setArguments([$ref = new Reference('target')]);
                $graph->connect('-1', $root, 'target', $service, $ref, !$weak, $weak);

                (new InlineServiceDefinitionsPass())->process($builder);

                self::assertSame($ref, $root->getArgument(0));
                self::assertSame($service, $builder->getDefinition('target'));
            }
        }
    }

    public function testWrappersKeepReferencesAndExcludedConsumersAreStillVisited()
    {
        $builder = new ContainerBuilder();
        $ref = new Reference('service');
        $wrapper = new IteratorArgument([$ref]);
        $service = $builder->register('service');
        $root = $builder->register('root')->addTag('container.excluded')->setArguments([$wrapper, $ref]);
        $builder->getCompiler()->getServiceReferenceGraph()->connect('root', $root, 'service', $service, $ref);

        (new InlineServiceDefinitionsPass())->process($builder);

        self::assertSame($ref, $wrapper->getValues()[0]);
        self::assertSame($service, $root->getArgument(1));
    }

    public function testCloningDoesNotShareNestedPrivateDefinitions()
    {
        $builder = new ContainerBuilder();
        $ref = new Reference('item');
        $inner = (new Definition())->setShared(false);
        $service = $builder->register('item')->setShared(false)->setArguments([$inner]);
        $root = $builder->register('root')->setArguments([$ref, $ref]);
        $builder->getCompiler()->getServiceReferenceGraph()->connect('root', $root, 'item', $service, $ref);
        (new InlineServiceDefinitionsPass())->process($builder);

        self::assertNotSame($service, $root->getArgument(0));
        self::assertNotSame($root->getArgument(0), $root->getArgument(1));
        self::assertNotSame($inner, $root->getArgument(0)->getArgument(0));
        self::assertNotSame($root->getArgument(0)->getArgument(0), $root->getArgument(1)->getArgument(0));
    }

    public function testLoggingCanChangeTheNextDefinition()
    {
        $builder = new class extends ContainerBuilder {
            public function log(CompilerPassInterface $pass, string $message): void
            {
                parent::log($pass, $message);
                $this->getDefinition('second')->setLazy(true);
            }
        };
        $first = $builder->register('first');
        $builder->register('second');
        $root = $builder->register('root')->setArguments([new Reference('first'), $ref = new Reference('second')]);
        (new AnalyzeServiceReferencesPass())->process($builder);
        (new InlineServiceDefinitionsPass())->process($builder);

        self::assertSame($first, $root->getArgument(0));
        self::assertSame($ref, $root->getArgument(1));
        self::assertCount(1, $builder->getCompiler()->getLog());
    }

    public function testCurrentIdIsPreservedWhenTheNextRoundHasNoEdges()
    {
        $pass = new InlineServiceDefinitionsPass();
        $builder = new ContainerBuilder();
        $target = $builder->register('visible')->setPublic(true);
        $root = $builder->register('0')->setArguments([$ref = new Reference('visible')]);
        $builder->getCompiler()->getServiceReferenceGraph()->connect('0', $root, 'visible', $target, $ref);
        $pass->process($builder);
        $pass->process(new ContainerBuilder());

        self::assertSame('0', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
        self::assertSame($ref, $root->getArgument(0));
    }

    public function testExceptionReleasesTransientGraphAndCloneState()
    {
        $pass = new InlineServiceDefinitionsPass();
        $builder = new ContainerBuilder();
        $service = $builder->register('self')->setShared(false)->setArguments([$ref = new Reference('self')]);
        $builder->getCompiler()->getServiceReferenceGraph()->connect('self', $service, 'self', $service, $ref);
        try {
            $pass->process($builder);
            self::fail('Expected recursive cloning to fail.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame(['self', 'self'], $e->getPath());
        }
        foreach (['connectedIds', 'inlinedIds', 'notInlinedIds', 'notInlinableIds', 'cloningIds'] as $name) {
            self::assertSame([], (new ReflectionProperty($pass, $name))->getValue($pass));
        }
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        self::assertNull((new ReflectionProperty($pass, 'graph'))->getValue($pass));
    }
}
