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
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\RemoveUnusedDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class UnusedDefinitionsTest extends TestCase
{
    public function testAliasTargetsCyclesAndWeakEdgesKeepTheirOwnIds()
    {
        $builder = new ContainerBuilder();
        $builder->register('01')->setArguments([new Reference('1')]);
        $builder->register('hole');
        $builder->register('1')->setArguments([new TypedReference('01', 'Service')]);
        $builder->register('weak');
        $builder->register('.hidden');
        $builder->register('chain');
        $builder->removeDefinition('hole');
        $builder->setAlias('entry', '01')->setPublic(true);
        $builder->setAlias('private', 'chain');
        $builder->setAlias('public', 'private')->setPublic(true);
        $builder->register('root')->setPublic(true)->setArguments([
            new Reference('weak', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE),
            new Reference('absent'),
            new Reference('1'),
        ]);

        (new RemoveUnusedDefinitionsPass())->process($builder);
        self::assertSame(['service_container', '01', 1, 'root'], array_keys($builder->getDefinitions()));
        self::assertSame(['hole', 'weak', 'chain'], array_keys($builder->getRemovedIds()));
        self::assertSame(array_map(static fn ($id) => RemoveUnusedDefinitionsPass::class.': Removed service "'.$id.'"; reason: unused.', ['weak', '.hidden', 'chain']), $builder->getCompiler()->getLog());
    }

    public function testOnlyTrackedCallablesAndTheirNestedDependenciesAreTraversed()
    {
        $builder = new ContainerBuilder();
        foreach (['arg', 'prop', 'method', 'factory', 'setup', 'untracked'] as $id) {
            $builder->register($id);
        }
        $inline = (new Definition())->setArguments([new IteratorArgument([new Reference('arg')])])
            ->setProperty('p', new ServiceLocatorArgument(['key' => new Reference('prop')]))
            ->addMethodCall('with', [[new Reference('method')]], true)
            ->setFactory([new Reference('factory'), 'create'])
            ->setConfigurator([new Reference('setup'), 'configure']);
        $builder->register('root')->setPublic(true)->setArguments([$inline])
            ->setFactory([new Reference('untracked'), 'make'])->setChanges([]);
        $calls = $inline->getMethodCalls();

        (new RemoveUnusedDefinitionsPass())->process($builder);
        self::assertSame(['untracked' => true], $builder->getRemovedIds());
        self::assertSame($calls, $inline->getMethodCalls());
        self::assertSame([], $builder->getDefinition('root')->getChanges());
    }

    public function testCallbackCanChangeTheTargetBeforeTheNextWave()
    {
        $builder = new ContainerBuilder();
        $builder->register('old');
        $builder->register('late');
        $builder->register('target')->setArguments([new Reference('old')]);
        $builder->register('root')->setPublic(true)->setArguments([new Reference('target')]);
        $arg = new class($builder) extends IteratorArgument {
            public int $writes = 0;

            public function __construct(private ContainerBuilder $builder)
            {
            }

            public function getValues(): array
            {
                return [];
            }

            public function setValues(array $values): void
            {
                ++$this->writes;
                $this->builder->register('target')->setArguments([new Reference('late')]);
            }
        };
        $builder->register('custom')->setPublic(true)->setArguments([$arg]);

        (new RemoveUnusedDefinitionsPass())->process($builder);
        self::assertSame(1, $arg->writes);
        self::assertSame(['old' => true], $builder->getRemovedIds());
        self::assertTrue($builder->hasDefinition('late'));
    }

    public function testRemovedCallsAreRenumberedBeforeTheNextAppend()
    {
        $builder = new ContainerBuilder();
        $builder->register('kept');
        $ref = new Reference('kept');
        $root = $builder->register('root')->setPublic(true)
            ->addMethodCall('before')->addMethodCall('after', [$ref])->removeMethodCall('before');
        $empty = $builder->register('empty')->setPublic(true)->addMethodCall('old')->removeMethodCall('old');

        (new RemoveUnusedDefinitionsPass())->process($builder);
        $root->addMethodCall('next');
        $empty->addMethodCall('new');
        self::assertSame([['after', [$ref]], ['next', []]], $root->getMethodCalls());
        self::assertSame([['new', []]], $empty->getMethodCalls());
    }

    public function testExceptionClearsPendingReferencesBeforeReuse()
    {
        $builder = new ContainerBuilder();
        $builder->register('root')->setPublic(true)->setArguments([new Reference('stale'), new class('bad') extends Reference {
            public function getInvalidBehavior(): int
            {
                throw new LogicException('stop');
            }
        }]);
        $pass = new RemoveUnusedDefinitionsPass();
        try {
            $pass->process($builder);
            self::fail('Expected the custom getter to run.');
        } catch (LogicException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        $other = new ContainerBuilder();
        $other->register('stale');
        $pass->process($other);
        self::assertFalse($other->hasDefinition('stale'));
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
    }
}
