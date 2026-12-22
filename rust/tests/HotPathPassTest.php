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
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveHotPathPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class HotPathPassTest extends TestCase
{
    private const TAG = 'container.hot_path';

    public function testEarlierAndLaterDefinitionsCloseACycleWithoutDuplicatingTags()
    {
        $builder = new ContainerBuilder();
        $before = $builder->register('before')->addArgument(new Reference('after'));
        $root = $builder->register('root')->addTag(self::TAG, ['source' => 'app'])
            ->setProperties(['inner' => new Definition(null, [new Reference('before')])]);
        $after = $builder->register('after')->addMethodCall('back', [new Reference('before'), new Reference('root')]);
        $pass = new ResolveHotPathPass();
        $pass->process($builder);
        $pass->process($builder);

        self::assertSame([[]], $before->getTag(self::TAG));
        self::assertSame([[]], $after->getTag(self::TAG));
        self::assertSame([['source' => 'app']], $root->getTag(self::TAG));
        self::assertSame('after', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testExcludedTargetsAreTaggedWithoutFollowingTheirOutgoingReferences()
    {
        $builder = new ContainerBuilder();
        $builder->register('root')->addTag(self::TAG)->addArgument(new Reference('excluded'));
        $regular = $builder->register('42');
        $excluded = $builder->register('excluded')->addTag('container.excluded')->addArgument(new Reference('42'));
        $pass = new ResolveHotPathPass();
        $pass->process($builder);

        self::assertSame([[]], $excluded->getTag(self::TAG));
        self::assertFalse($regular->hasTag(self::TAG));
        self::assertSame('42', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testLazyProxyUsesOnlyTheResolvedTarget()
    {
        $builder = new ContainerBuilder();
        $original = $builder->register('original');
        $target = $builder->register('direct');
        $iterator = $builder->register('iterator');
        $lazy = new LazyProxyArgument(new Reference('original'));
        $lazy->setValues([new Reference('original'), [], new Reference('direct')]);
        $builder->register('consumer')->addTag(self::TAG)->setArguments([$lazy, new IteratorArgument([new Reference('iterator')])]);
        (new ResolveHotPathPass())->process($builder);

        self::assertFalse($original->hasTag(self::TAG));
        self::assertTrue($target->hasTag(self::TAG));
        self::assertFalse($iterator->hasTag(self::TAG));
    }

    public function testNumericIdsWeakTargetsAndDeprecatedServices()
    {
        $builder = new ContainerBuilder();
        $numeric = $builder->register('7');
        $weak = $builder->register('007');
        $old = $builder->register('old')->setDeprecated('example/app', '1.0', '%service_id% is old.')->addTag(self::TAG);
        $root = $builder->register('entry')->addTag(self::TAG);
        $root->setArguments([new Reference('7'), new Reference('007', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE), new Reference('old'), new Reference('service_container')]);

        (new ResolveHotPathPass())->process($builder);

        self::assertTrue($numeric->hasTag(self::TAG));
        self::assertFalse($weak->hasTag(self::TAG));
        self::assertFalse($old->hasTag(self::TAG));
        self::assertFalse($builder->getDefinition('service_container')->hasTag(self::TAG));
    }

    public function testOneDefinitionCanHaveTwoNames()
    {
        $builder = new ContainerBuilder();
        $shared = $builder->register('excluded')->addTag('container.excluded')->addArgument(new Reference('tail'));
        $builder->setDefinition('copy', $shared);
        $tail = $builder->register('tail');
        $builder->register('main')->addTag(self::TAG)->addArgument(new Reference('copy'))->addArgument(new Reference('excluded'));
        (new ResolveHotPathPass())->process($builder);

        self::assertSame([[]], $shared->getTag(self::TAG));
        self::assertFalse($tail->hasTag(self::TAG));
    }

    public function testThrowingSetterLeavesPartialWritesAndThePassCanBeReused()
    {
        $builder = new ContainerBuilder();
        $builder->register('source')->addTag(self::TAG)->setArguments([new Reference('before'), new Reference('failure'), new Reference('after')]);
        $before = $builder->register('before');
        $builder->setDefinition('failure', new class extends Definition {
            public function addTag(string $name, array $attributes = []): static
            {
                throw new LogicException('interrupted');
            }
        });
        $after = $builder->register('after');
        $pass = new ResolveHotPathPass();
        try {
            $pass->process($builder);
            self::fail('The custom setter must run.');
        } catch (LogicException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }
        self::assertTrue($before->hasTag(self::TAG));
        self::assertFalse($after->hasTag(self::TAG));
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        $builder->removeDefinition('failure');
        $pass->process($builder);
        self::assertTrue($after->hasTag(self::TAG));
    }
}
