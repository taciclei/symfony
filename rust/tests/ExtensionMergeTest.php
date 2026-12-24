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
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\BadMethodCallException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

final class ExtensionMergeTest extends TestCase
{
    public function testServicesAndAliasesWinOverOppositeKinds()
    {
        $container = new ContainerBuilder();
        $first = $container->register('first');
        $alias = $container->setAlias('second', 'first');
        $container->registerExtension(new MergeStoreExtension());
        $container->loadFromExtension('store');

        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame($first, $container->getDefinition('first'));
        self::assertSame($alias, $container->getAlias('second'));
        self::assertFalse($container->hasAlias('first'));
        self::assertFalse($container->hasDefinition('second'));
        self::assertSame(['service_container', 'added', 'first'], array_keys($container->getDefinitions()));
    }

    public function testSerializationCanRemoveAnotherService()
    {
        $container = new ContainerBuilder();
        $original = $container->register('replace');
        $later = $container->register('later');
        $new = new RemovingOnSerializeDefinition($container);
        $container->registerExtension(new MergeStoreExtension(static fn (ContainerBuilder $builder) => $builder->setDefinition('replace', $new)));

        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame(1, $new->calls);
        self::assertSame($original, $container->getDefinition('replace'));
        self::assertSame($later, $container->getDefinition('later'));
        self::assertArrayNotHasKey('later', $container->getRemovedIds());
    }

    public function testDestructionDuringRestoreCanChangeALaterDefinition()
    {
        $container = new ContainerBuilder();
        $first = $container->register('first');
        $later = $container->register('later');
        $container->registerExtension(new MergeStoreExtension(static function (ContainerBuilder $builder) {
            $builder->setDefinition('first', new RemovingOnDestructDefinition($builder));
        }));

        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame($first, $container->getDefinition('first'));
        self::assertSame($later, $container->getDefinition('later'));
    }

    public function testCustomCastStillRunsInAliasOrder()
    {
        $container = new ContainerBuilder();
        $custom = new class('target') extends Alias {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return parent::__toString();
            }
        };
        $container->setAlias('custom', $custom);
        $container->setAlias('next', 'target');

        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame(2, $custom->calls);
    }

    public function testCircularAliasStillThrows()
    {
        $container = new ContainerBuilder();
        $alias = $container->setAlias('custom', 'target');
        (new ReflectionProperty(Alias::class, 'id'))->setValue($alias, 'custom');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An alias cannot reference itself');
        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testCompiledBuilderStillRejectsRestoration()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $this->expectException(BadMethodCallException::class);
        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testCustomSettersSeeUnchangedServices()
    {
        $container = new class extends ContainerBuilder {
            public array $calls = [];

            public function addDefinitions(array $definitions): void
            {
                $this->calls[] = array_keys($definitions);
                parent::addDefinitions($definitions);
            }

            public function addAliases(array $aliases): void
            {
                $this->calls[] = array_keys($aliases);
                parent::addAliases($aliases);
            }
        };
        $container->register('service');
        $container->setAlias('alias', 'service');
        $container->calls = [];

        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame([['service_container', 'service'], ['alias']], $container->calls);
    }

    public function testNumericServiceIdsKeepTheirKeys()
    {
        $container = new ContainerBuilder();
        $original = $container->register('-5');
        $alias = $container->setAlias('002', '-5');
        $container->registerExtension(new MergeStoreExtension(static fn (ContainerBuilder $builder) => $builder->setAlias('-5', 'other')));

        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame(['service_container', -5], array_keys($container->getDefinitions()));
        self::assertSame($original, $container->getDefinition('-5'));
        self::assertSame($alias, $container->getAlias('002'));
    }
}

final class MergeStoreExtension implements ExtensionInterface, PrependExtensionInterface
{
    public function __construct(private ?Closure $before = null)
    {
    }

    public function prepend(ContainerBuilder $container): void
    {
        if ($this->before) {
            ($this->before)($container);
        }
    }

    public function getAlias(): string
    {
        return 'store';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->setAlias('first', 'added');
        $container->register('second');
        $container->register('added');
    }
}

final class RemovingOnSerializeDefinition extends Definition
{
    public int $calls = 0;

    public function __construct(private ContainerBuilder $builder)
    {
        parent::__construct();
    }

    public function __serialize(): array
    {
        ++$this->calls;
        $this->builder->removeDefinition('later');

        throw new RuntimeException('Use the original definition.');
    }
}

final class RemovingOnDestructDefinition extends Definition
{
    public function __construct(private ContainerBuilder $builder)
    {
        parent::__construct();
    }

    public function __serialize(): array
    {
        return [];
    }

    public function __destruct()
    {
        $this->builder->removeDefinition('later');
    }
}
