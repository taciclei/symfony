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
use Symfony\Component\DependencyInjection\Compiler\CheckFactoryBuilderCircularReferencePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;

final class FactoryBuilderCyclesTest extends TestCase
{
    public function testAliasTargetsAndSuccessfulBranchUseResolvedNames()
    {
        $container = new ContainerBuilder();
        $container->setAlias('make', 'builder');
        $container->setAlias('back', 'result');
        $container->setAlias('result', 'product');
        $container->register('product')->setFactory([new Reference('make'), 'build']);
        $container->register('builder')->setProperty('children', [new Reference('other'), new Reference('child')]);
        $container->register('other')->addArgument(new Reference('other'));
        $container->register('child')->setFactory([new Reference('mid'), 'create']);
        $container->register('mid')->addArgument(new Reference('back'));

        $this->assertCycle($container, ['product', 'builder', 'child', 'mid', 'product']);
    }

    public function testInlineDefinitionRunsSetupButNamedDefinitionStopsAtConstruction()
    {
        $container = new ContainerBuilder();
        $consumer = $container->register('consumer')->setConfigurator(new Reference('product'));
        $builder = (new Definition())->setProperty('item', new Reference('consumer'));
        $container->register('product')->setFactory($builder);
        $pass = new CheckFactoryBuilderCircularReferencePass();
        $pass->process($container);

        $builder->setProperty('item', $consumer);
        $this->assertCycle($container, ['product', 'product'], $pass);
        $builder->setProperties([]);
        $pass->process($container);
        self::assertSame($consumer, $container->getDefinition('consumer'));
    }

    public function testVisitedServicesBelongToOneProduct()
    {
        $container = new ContainerBuilder();
        $container->register('first')->setFactory(new Reference('make'));
        $container->register('second')->setFactory(new Reference('make'));
        $container->register('make')->addMethodCall('load', [new Reference('link')]);
        $link = $container->register('link')->setSynthetic(true)->addArgument(new Reference('second'));
        (new CheckFactoryBuilderCircularReferencePass())->process($container);

        $link->setSynthetic(false);
        $this->assertCycle($container, ['second', 'make', 'link', 'second']);
    }

    public function testOriginalArrayKeysAndHolesInTheDefinitionList()
    {
        $container = new ContainerBuilder();
        $container->register('discard');
        $container->register('17')->setFactory(new Reference('source'));
        $container->register('source')->setProperty('target', new Reference('17'));
        $container->removeDefinition('discard');

        $this->assertCycle($container, [17, 'source', 17]);
    }

    public function testCustomGetterCanChangeTheFollowingProduct()
    {
        $container = new ContainerBuilder();
        $first = new class extends Definition {
            public Definition $next;
            public int $calls = 0;

            public function getFactory(): ?array
            {
                ++$this->calls;
                $this->next->setFactory(new Reference('builder'));

                return null;
            }
        };
        $container->setDefinition('first', $first);
        $first->next = $container->register('second');
        $container->register('builder')->setConfigurator(new Reference('second'));

        $this->assertCycle($container, ['second', 'builder', 'second']);
        self::assertSame(1, $first->calls);
    }

    public function testFirstFailureStopsBeforeLaterGetter()
    {
        $container = new ContainerBuilder();
        $container->register('first')->setFactory(new Reference('builder'));
        $container->register('builder')->setProperty('value', new Reference('first'));
        $container->setDefinition('later', new class extends Definition {
            public function getFactory(): ?array
            {
                throw new LogicException('Unexpected later getter.');
            }
        });

        $this->assertCycle($container, ['first', 'builder', 'first']);
    }

    public function testDeepSetupIsStillChecked()
    {
        $container = new ContainerBuilder();
        $container->register('deep')->setFactory(new Reference('start'));
        $value = new Reference('deep');
        for ($i = 0; $i < 80; ++$i) {
            $value = [$value];
        }
        $container->register('start')->setProperty('value', $value);

        $this->assertCycle($container, ['deep', 'start', 'deep']);
    }

    private function assertCycle(ContainerBuilder $container, array $path, ?CheckFactoryBuilderCircularReferencePass $pass = null): void
    {
        try {
            ($pass ?? new CheckFactoryBuilderCircularReferencePass())->process($container);
            self::fail('Expected a factory builder cycle.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame((string) $path[0], $e->getServiceId());
            self::assertSame($path, $e->getPath());
            self::assertSame(sprintf('Circular reference detected for service "%s", path: "%s".', $path[0], implode(' -> ', $path)), $e->getMessage());
        }
    }
}
