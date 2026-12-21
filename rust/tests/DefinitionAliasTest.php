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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveReferencesToAliasesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class DefinitionAliasTest extends TestCase
{
    public function testEveryLookupReadsTheCurrentMap()
    {
        $container = new ContainerBuilder();
        $original = $container->register('a', 'First');
        $next = $container->registerChild('b', 'a');
        $container->setAlias('front', '01');
        $container->setAlias('01', '1');
        $container->setAlias('1', 'a');
        self::assertSame($original, $container->findDefinition('front'));
        $container->setAlias('1', 'b');
        self::assertSame($next, $container->findDefinition('front'));
        self::assertInstanceOf(ChildDefinition::class, $next);
        $replacement = $container->register('01', 'Replacement');
        self::assertSame($replacement, $container->findDefinition('front'));
        self::assertSame($original, $container->findDefinition('a'));
    }

    public function testLongChainsPreserveDefinitionIdentity()
    {
        $container = new ContainerBuilder();
        $expected = $container->register('target');
        $id = 'target';
        for ($i = 0; $i < 1024; ++$i) {
            $container->setAlias('link.'.$i, $id);
            $id = 'link.'.$i;
        }
        self::assertSame($expected, $container->findDefinition($id));
        self::assertSame($expected, $container->findDefinition('link.512'));
    }

    public function testDanglingAliasReportsTheLastId()
    {
        $container = new ContainerBuilder();
        $container->setAlias('entry', 'next');
        $container->setAlias('next', "absent\0\xff");
        try {
            $container->findDefinition('entry');
            self::fail('Missing target.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame("absent\0\xff", $e->getId());
            self::assertNull($e->getSourceId());
            self::assertSame([], $e->getAlternatives());
        }
    }

    public function testCyclePathsDependOnTheCaller()
    {
        $container = new ContainerBuilder();
        $container->register('service')->addArgument(new Reference('start'));
        $container->setAlias('start', '01');
        $container->setAlias('01', '1');
        $container->setAlias('1', 'loop');
        $container->setAlias('loop', '01');

        try {
            $container->findDefinition('start');
            self::fail('Expected a circular definition.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame('01', $e->getServiceId());
            self::assertSame(['01', '1', 'loop', '01'], $e->getPath());
        }
        try {
            (new ResolveReferencesToAliasesPass())->process($container);
            self::fail('Expected a circular reference.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame('01', $e->getServiceId());
            self::assertSame(['start', '01', 1, 'loop', '01'], $e->getPath());
        }
    }

    public function testReferencesPreserveBehaviorAndUnchangedInstances()
    {
        $container = new ContainerBuilder();
        $container->register('target', 'A');
        $container->setAlias('entry', 'middle')->setPublic(true);
        $container->setAlias('middle', 'target');
        $direct = new TypedReference('target', 'A', ContainerInterface::IGNORE_ON_INVALID_REFERENCE, 'client');
        $aliased = new TypedReference('entry', 'A', ContainerInterface::NULL_ON_INVALID_REFERENCE, 'client');
        $service = $container->register('consumer')->setArguments([$direct, ['indirect' => $aliased]]);
        $service->setFactory([new Reference('entry'), 'build']);
        (new ResolveReferencesToAliasesPass())->process($container);
        self::assertSame($direct, $service->getArgument(0));
        $resolved = $service->getArgument(1)['indirect'];
        self::assertSame(Reference::class, $resolved::class);
        self::assertSame('target', (string) $resolved);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $resolved->getInvalidBehavior());
        self::assertSame('target', (string) $service->getFactory()[0]);
        self::assertTrue($container->getAlias('entry')->isPublic());
        self::assertSame('target', (string) $container->getAlias('entry'));
    }

    public function testDeprecationCallbackCanChangeTheTarget()
    {
        $container = new ContainerBuilder();
        $container->register('before');
        $container->register('after');
        $container->setAlias('legacy', 'before')->setDeprecated('vendor/pkg', '1.0', 'Use another service than %alias_id%.');
        $consumer = $container->register('consumer')->addArgument(new Reference('legacy'));
        $messages = [];
        set_error_handler(static function (int $type, string $message) use ($container, &$messages): bool {
            $messages[] = $message;
            $container->setAlias('legacy', 'after');

            return true;
        }, \E_USER_DEPRECATED);
        try {
            (new ResolveReferencesToAliasesPass())->process($container);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $messages);
        self::assertStringContainsString('legacy', $messages[0]);
        self::assertStringContainsString('consumer', $messages[0]);
        self::assertSame('after', (string) $consumer->getArgument(0));
    }

    public function testCustomAliasIsCastOnlyByPhp()
    {
        $container = new ContainerBuilder();
        $first = $container->register('first');
        $other = $container->register('other');
        $dynamic = new class('first') extends Alias {
            public int $reads = 0;

            public function __toString(): string
            {
                return ++$this->reads < 3 ? 'first' : 'other';
            }
        };
        $container->setAlias('entry', 'dynamic');
        $container->setAlias('dynamic', $dynamic);
        self::assertSame($first, $container->findDefinition('entry'));
        self::assertSame($other, $container->findDefinition('entry'));
        self::assertSame(3, $dynamic->reads);
    }

    public function testBuilderOverridesRemainVisible()
    {
        $container = new class extends ContainerBuilder {
            public array $names = [];

            public function getDefinition(string $id): Definition
            {
                $this->names[] = $id;

                return parent::getDefinition($id);
            }

            public function hasAlias(string $id): bool
            {
                return 'virtual' === $id || parent::hasAlias($id);
            }

            public function getAlias(string $id): Alias
            {
                return 'virtual' === $id ? new Alias('actual') : parent::getAlias($id);
            }
        };
        $target = $container->register('actual');
        $container->setAlias('ordinary', 'actual');
        self::assertSame($target, $container->findDefinition('ordinary'));
        self::assertSame(['actual'], $container->names);
        $service = $container->register('consumer')->addArgument(new Reference('virtual'));
        (new ResolveReferencesToAliasesPass())->process($container);
        self::assertSame('actual', (string) $service->getArgument(0));
    }

    public function testAliasAndServiceCyclesStayCollectable()
    {
        $container = new ContainerBuilder();
        $service = $container->register('target')->addArgument($container);
        $alias = $container->setAlias('entry', 'target');
        $weak = WeakReference::create($service);
        $link = WeakReference::create($alias);
        self::assertSame($service, $container->findDefinition('entry'));
        unset($service, $alias, $container);
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertNull($link->get());
    }
}
