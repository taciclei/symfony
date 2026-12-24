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
use Symfony\Component\DependencyInjection\Compiler\AliasDeprecatedPublicServicesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class PrivateReferencesTest extends TestCase
{
    public function testDistinctReplacementsPreserveKeysAndBehavior()
    {
        $container = $this->container();
        $ref = new Reference('legacy', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $untouched = new Reference('other');
        $args = [7 => $ref, 'nested' => [-1 => $ref, 4 => $untouched]];
        $consumer = $container->register('consumer')->setArguments($args)
            ->setProperty('reader', $ref)->addMethodCall('set', ['reader' => $ref], true);
        (new AliasDeprecatedPublicServicesPass())->process($container);

        self::assertSame([7, 'nested'], array_keys($consumer->getArguments()));
        self::assertSame($untouched, $consumer->getArgument('nested')[4]);
        self::assertTrue($consumer->getMethodCalls()[0][2]);
        $replacements = [$consumer->getArgument(7), $consumer->getArgument('nested')[-1], $consumer->getProperties()['reader'], $consumer->getMethodCalls()[0][1]['reader']];
        self::assertCount(4, array_unique(array_map(spl_object_id(...), $replacements)));
        foreach ($replacements as $replacement) {
            self::assertSame('.container.private.legacy', (string) $replacement);
            self::assertSame($ref->getInvalidBehavior(), $replacement->getInvalidBehavior());
        }
        self::assertSame('legacy', (string) $args[7]);
    }

    public function testTypedReferenceBecomesAPlainReference()
    {
        $container = $this->container();
        $ref = new TypedReference('legacy', stdClass::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $consumer = $container->register('consumer')->addArgument($ref);
        (new AliasDeprecatedPublicServicesPass())->process($container);

        self::assertSame(Reference::class, $consumer->getArgument(0)::class);
        self::assertSame('.container.private.legacy', (string) $consumer->getArgument(0));
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $consumer->getArgument(0)->getInvalidBehavior());
    }

    public function testFactoriesConfiguratorsAndArgumentWrappers()
    {
        $container = $this->container();
        $iterator = new IteratorArgument(['key' => new Reference('legacy')]);
        $child = new Definition(null, [$iterator]);
        $service = $container->register('consumer')->addArgument($child)
            ->setFactory([new Reference('legacy'), 'make'])->setConfigurator([new Reference('legacy'), 'configure']);
        (new AliasDeprecatedPublicServicesPass())->process($container);

        self::assertSame('.container.private.legacy', (string) $iterator->getValues()['key']);
        self::assertSame('.container.private.legacy', (string) $service->getFactory()[0]);
        self::assertSame('.container.private.legacy', (string) $service->getConfigurator()[0]);
    }

    public function testExcludedAndNonPublicServicesKeepTheirReferences()
    {
        $container = $this->container();
        $container->getDefinition('legacy')->setPublic(false);
        $container->register('visible')->setPublic(true)->addTag('container.private', ['package' => 'app/test', 'version' => '1.0']);
        $ref = new Reference('legacy');
        $visible = new Reference('visible');
        $excluded = $container->register('excluded')->addTag('container.excluded')->addArgument($visible);
        $consumer = $container->register('consumer')->addArgument($ref);
        (new AliasDeprecatedPublicServicesPass())->process($container);

        self::assertFalse($container->hasAlias('legacy'));
        self::assertSame($ref, $consumer->getArgument(0));
        self::assertSame($visible, $excluded->getArgument(0));
    }

    public function testNumericAndBinaryServiceIds()
    {
        $container = new ContainerBuilder();
        foreach (['0', "a\xff"] as $id) {
            $container->register($id)->setPublic(true)->addTag('container.private', ['package' => 'app/test', 'version' => '1.0']);
        }
        $consumer = $container->register('consumer')->setArguments([new Reference('0'), new Reference("a\xff")]);
        (new AliasDeprecatedPublicServicesPass())->process($container);

        self::assertSame('.container.private.0', (string) $consumer->getArgument(0));
        self::assertSame(".container.private.a\xff", (string) $consumer->getArgument(1));
    }

    public function testCustomReferenceCanChangeLaterFields()
    {
        $container = $this->container();
        $consumer = $container->register('consumer');
        $ref = new class($consumer) extends Reference {
            public int $reads = 0;

            public function __construct(private Definition $consumer)
            {
                parent::__construct('legacy');
            }

            public function __toString(): string
            {
                ++$this->reads;
                $this->consumer->setProperty('new', new Reference('legacy'));

                return parent::__toString();
            }
        };
        $consumer->addArgument($ref);
        (new AliasDeprecatedPublicServicesPass())->process($container);

        self::assertSame(1, $ref->reads);
        self::assertSame('.container.private.legacy', (string) $consumer->getProperties()['new']);
    }

    public function testValidationFailureLeavesEarlierAliasAndSkipsTraversal()
    {
        $container = $this->container();
        $container->register('broken')->addTag('container.private', ['package' => 'app/test']);
        $ref = new Reference('legacy');
        $consumer = $container->register('consumer')->addArgument($ref);
        $pass = new AliasDeprecatedPublicServicesPass();
        try {
            $pass->process($container);
            self::fail('Missing version accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('"version"', $e->getMessage());
        }
        self::assertTrue($container->hasAlias('legacy'));
        self::assertSame($ref, $consumer->getArgument(0));

        $other = new ContainerBuilder();
        $next = $other->register('next')->addArgument($ref);
        $pass->process($other);
        self::assertSame('.container.private.legacy', (string) $next->getArgument(0));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('legacy')->setPublic(true)->addTag('container.private', ['package' => 'app/test', 'version' => '1.0']);

        return $container;
    }
}
