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
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class RuntimeReceiversTest extends TestCase
{
    public function testFactoryCanReplaceConfiguratorTargetBeforeSetup()
    {
        $builder = new ContainerBuilder();
        $builder->set('original', new RuntimeReceiver('initial'));
        $builder->setAlias('first', 'second');
        $builder->setAlias('second', 'original');
        $builder->register('item', ReceiverProduct::class)
            ->setShared(false)
            ->setFactory([new TypedReference('first', RuntimeReceiver::class), 'replace'])
            ->addArgument(new Reference('service_container'))
            ->setConfigurator([new Reference('first'), 'configure']);

        self::assertSame(['initial', 'next'], $builder->get('item')->events);
        self::assertSame(['next', 'next'], $builder->get('item')->events);
    }

    public function testOneInlineDefinitionIsReusedWithinEachCreation()
    {
        $builder = new ContainerBuilder();
        $source = (new Definition(RuntimeReceiver::class, ['inline']))->setShared(false);
        $builder->register('item', ReceiverProduct::class)
            ->setShared(false)
            ->setFactory([$source, 'make'])
            ->setConfigurator([$source, 'configure']);
        $first = $builder->get('item');
        $second = $builder->get('item');
        self::assertSame($first->maker, $first->configuredBy);
        self::assertSame($second->maker, $second->configuredBy);
        self::assertNotSame($first->maker, $second->maker);
    }

    public function testConfiguratorWritesThroughAPhpReferenceButFactoryDoesNot()
    {
        $builder = new ContainerBuilder();
        $builder->set('source', $source = new RuntimeReceiver('shared'));
        $factory = $setup = new Reference('source');
        $builder->register('item', ReceiverProduct::class)
            ->setFactory([&$factory, 'make'])
            ->setConfigurator([&$setup, 'configure']);

        self::assertSame(['shared', 'shared'], $builder->get('item')->events);
        self::assertInstanceOf(Reference::class, $factory);
        self::assertSame($source, $setup);
    }

    public function testIgnoreUninitializedDoesNotFollowBuilderAlias()
    {
        $builder = new ContainerBuilder();
        $builder->set('source', new RuntimeReceiver('shared'));
        $builder->setAlias('alias', 'source');
        $definition = $builder->register('item', ReceiverProduct::class)
            ->setConfigurator([new Reference('alias', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE), 'configure']);
        try {
            $builder->get('item');
            self::fail('Expected an unavailable configurator.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('is not a callable', $e->getMessage());
        }

        self::assertFalse($builder->initialized('item'));
        $definition->setConfigurator([new Reference('alias'), 'configure']);
        self::assertSame(['shared'], $builder->get('item')->events);
    }

    public function testCustomReferenceAndBagKeepTheirResolutionOrder()
    {
        $calls = new ArrayObject();
        $builder = new ContainerBuilder(new class($calls) extends ParameterBag {
            public function __construct(private ArrayObject $calls)
            {
            }

            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                if ($value instanceof Reference) {
                    $this->calls[] = 'resolve';
                }

                return parent::resolveValue($value, $resolving);
            }
        });
        $ref = new class($calls) extends Reference {
            public function __construct(private ArrayObject $calls)
            {
                parent::__construct('unused');
            }

            public function __toString(): string
            {
                $this->calls[] = 'id';

                return 'source';
            }

            public function getInvalidBehavior(): int
            {
                $this->calls[] = 'mode';

                return parent::getInvalidBehavior();
            }
        };
        $builder->set('source', new RuntimeReceiver('resolved'));
        $builder->register('item', ReceiverProduct::class)
            ->setFactory([$ref, 'make'])
            ->setConfigurator([$ref, 'configure']);

        self::assertSame(['resolved', 'resolved'], $builder->get('item')->events);
        self::assertSame(['resolve', 'id', 'mode', 'resolve', 'id', 'mode'], $calls->getArrayCopy());
    }

    public function testParameterTargetIsReadAgainAfterTheFactory()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('name', RuntimeReceiver::class);
        $builder->register('item', ReceiverProduct::class)
            ->setFactory(['%name%', 'redirect'])
            ->addArgument(new Reference('service_container'))
            ->setConfigurator(['%name%', 'complete']);
        self::assertSame(['redirect', 'complete'], $builder->get('item')->events);
    }

    public function testUnsharedReceiverUsesTheInlineMapOnlyDuringConstruction()
    {
        $builder = new ContainerBuilder();
        $builder->register('source', RuntimeReceiver::class)->addArgument('fresh')->setShared(false);
        $builder->setAlias('alias', 'source');
        $builder->register('item', ReceiverProduct::class)
            ->setShared(false)
            ->setFactory([new Reference('alias'), 'make'])
            ->setConfigurator([new Reference('source'), 'configure']);

        $first = $builder->get('item');
        self::assertSame($first->maker, $first->configuredBy);
        self::assertNotSame($first->maker, $builder->get('item')->maker);
        self::assertFalse($builder->initialized('source'));
    }

    public function testCustomBagSeesTheEmptyConstructorList()
    {
        $builder = new ContainerBuilder(new class extends ParameterBag {
            private bool $first = true;

            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                if ($this->first && [] === $value) {
                    $this->first = false;

                    return ['from bag'];
                }

                return parent::resolveValue($value, $resolving);
            }
        });
        $builder->register('source', RuntimeReceiver::class);
        self::assertSame(['from bag'], $builder->get('source')->make()->events);
    }

    public function testArgumentParametersAndReferencesKeepTheirCurrentValues()
    {
        $builder = new ContainerBuilder();
        $builder->register('source', RuntimeReceiver::class)
            ->setShared(false)
            ->addArgument('%name%');
        foreach (['first', 'second'] as $name) {
            $builder->setParameter('name', $name);
            self::assertSame([$name], $builder->get('source')->make()->events);
        }
        $text = 'original';
        $builder->getDefinition('source')->setArguments([&$text]);
        self::assertSame(['original'], $builder->get('source')->make()->events);
        $text = '%%name%%';
        self::assertSame(['%name%'], $builder->get('source')->make()->events);
    }

    public function testNamedReceiverErrorsAreRaisedBeforeConstruction()
    {
        $builder = new ContainerBuilder();
        $builder->register('source', RuntimeReceiver::class)->addError('Invalid source.');
        $builder->register('item', ReceiverProduct::class)->setFactory([new Reference('source'), 'make']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid source.');
        $builder->get('item');
    }

    public function testCircularFactoryCanBeReplacedAfterFailure()
    {
        $builder = new ContainerBuilder();
        $builder->register('source', RuntimeReceiver::class)->setFactory([new Reference('item'), 'make']);
        $builder->register('item', ReceiverProduct::class)->setFactory([new Reference('source'), 'make']);
        try {
            $builder->get('item');
            self::fail('Expected a cycle.');
        } catch (Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException $e) {
            self::assertSame(['item', 'source', 'item'], $e->getPath());
        }

        $builder->set('source', new RuntimeReceiver('recovered'));
        self::assertSame(['recovered'], $builder->get('item')->events);
    }

    public function testAThrowingConfiguratorReleasesTheFailedInstance()
    {
        $builder = new ContainerBuilder();
        $builder->set('source', $source = new RuntimeReceiver('shared'));
        $builder->register('item', ReceiverProduct::class)
            ->setFactory([new Reference('source'), 'make'])
            ->setConfigurator([new Reference('source'), 'retry']);

        try {
            $builder->get('item');
            self::fail('Expected a failed first attempt.');
        } catch (RuntimeException $e) {
            self::assertSame('retry', $e->getMessage());
        }
        unset($e);

        self::assertNull($source->failed->get());
        self::assertFalse($builder->initialized('item'));
        self::assertSame(['shared', 'shared'], $builder->get('item')->events);
    }
}

final class ReceiverProduct
{
    public ?RuntimeReceiver $configuredBy = null;
    public array $events = [];

    public function __construct(public ?RuntimeReceiver $maker = null)
    {
    }

    public static function complete(self $item): void
    {
        $item->events[] = 'complete';
    }
}

final class RuntimeReceiver
{
    public ?WeakReference $failed = null;

    public function __construct(private string $name)
    {
    }

    public function make(): ReceiverProduct
    {
        $item = new ReceiverProduct($this);
        $item->events[] = $this->name;

        return $item;
    }

    public function replace(ContainerBuilder $builder): ReceiverProduct
    {
        $builder->set('original', new self('next'));

        return $this->make();
    }

    public function configure(ReceiverProduct $item): void
    {
        $item->configuredBy = $this;
        $item->events[] = $this->name;
    }

    public function retry(ReceiverProduct $item): void
    {
        if (!$this->failed) {
            $this->failed = WeakReference::create($item);

            throw new RuntimeException('retry');
        }

        $this->configure($item);
    }

    public static function redirect(ContainerBuilder $builder): ReceiverProduct
    {
        $builder->setParameter('name', ReceiverProduct::class);
        $item = new ReceiverProduct();
        $item->events[] = 'redirect';

        return $item;
    }
}
