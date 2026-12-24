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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveInvalidReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class InvalidReferencesTest extends TestCase
{
    public function testConstructorKeepsPositionsWhileCollectionsUseTheirOriginalKeys()
    {
        $container = new ContainerBuilder();
        $container->register('live');
        $live = new Reference('live');
        $drop = new Reference('absent', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $null = new Reference('absent', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $sparse = [$drop, $live, $drop, $live];
        unset($sparse[1]);
        $input = [$drop, [$drop, $live, $drop], $sparse, ['drop' => $drop, 4 => $null, 'keep' => $live]];
        $client = $container->register('client')->setArguments($input);
        (new ResolveInvalidReferencesPass())->process($container);

        self::assertSame([null, [$live], [3 => $live], [4 => null, 'keep' => $live]], $client->getArguments());
        self::assertSame([$drop, $live, $drop], $input[1]);
    }

    public function testPropertiesAndCallsHaveDifferentIgnoreDepths()
    {
        $container = new ContainerBuilder();
        $drop = new Reference('absent', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $null = new Reference('absent', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $client = $container->register('client')
            ->setProperties(['a' => $drop, 'b' => [$drop], 'c' => [[$drop, 1]], 'd' => $null])
            ->addMethodCall('drop', [123, $drop])
            ->addMethodCall('keep', [[$drop, 456]], true)
            ->addMethodCall('nullable', [$null]);

        (new ResolveInvalidReferencesPass())->process($container);

        self::assertSame(['c' => [[1]], 'd' => null], $client->getProperties());
        self::assertSame([['keep', [[456]], true], ['nullable', [null]]], $client->getMethodCalls());
    }

    public function testAliasesAndExcludedTargetsAreLookedUpOnEachRun()
    {
        $container = new ContainerBuilder();
        $target = $container->register('01')->addTag('container.excluded');
        $container->setAlias('1', '01');
        $byId = new Reference('01', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $byAlias = new Reference('1', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $client = $container->register('client')->setArguments([$byId, $byAlias]);
        $pass = new ResolveInvalidReferencesPass();
        $pass->process($container);
        self::assertSame([null, $byAlias], $client->getArguments());

        $target->clearTag('container.excluded');
        $container->removeAlias('1');
        $client->setArguments([$byId, $byAlias]);
        $pass->process($container);
        self::assertSame([$byId, null], $client->getArguments());
    }

    public function testNullableDecorationOnlyOverridesAMissingInnerService()
    {
        $container = new ContainerBuilder();
        $inner = new TypedReference('inner', 'Thing', ContainerInterface::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE);
        $client = $container->register('outer')->setArguments([$inner]);
        $client->innerServiceId = 'inner';
        $client->decorationOnInvalid = ContainerInterface::NULL_ON_INVALID_REFERENCE;
        $pass = new ResolveInvalidReferencesPass();
        $pass->process($container);
        self::assertSame([null], $client->getArguments());
        self::assertFalse($container->hasDefinition('.errored.outer.inner'));

        $container->register('inner');
        $client->setArguments([$inner]);
        $pass->process($container);
        self::assertSame([$inner], $client->getArguments());
    }

    public function testRuntimeErrorsRemainSpecificToTheConsumer()
    {
        $container = new ContainerBuilder();
        $missing = new TypedReference('missing', 'Thing', ContainerInterface::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE);
        foreach (['a', 'b'] as $id) {
            $container->register($id)->setArguments([new Reference('none', ContainerInterface::NULL_ON_INVALID_REFERENCE), $missing]);
        }
        (new ResolveInvalidReferencesPass())->process($container);
        foreach (['a', 'b'] as $id) {
            [$first, $reference] = $container->getDefinition($id)->getArguments();
            self::assertNull($first);
            self::assertInstanceOf(TypedReference::class, $reference);
            self::assertSame('.errored.'.$id.'.missing', (string) $reference);
            $definition = $container->getDefinition((string) $reference);
            self::assertSame('Thing', $definition->getClass());
            self::assertStringContainsString('"'.$id.'"', $definition->getErrors()[0]);
        }
    }

    public function testIgnoredDefinitionsAndChildDefinitions()
    {
        $container = new ContainerBuilder();
        $ref = new Reference('absent', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->register('parent')->addArgument($ref)->setAbstract(true);
        $container->register('generated')->addArgument($ref)->setSynthetic(true);
        $container->register('excluded')->addArgument($ref)->addTag('container.excluded');
        $child = new ChildDefinition('parent');
        $container->setDefinition('child', $child->addArgument($ref));
        (new ResolveInvalidReferencesPass())->process($container);

        foreach (['parent', 'generated', 'excluded'] as $id) {
            self::assertSame([$ref], $container->getDefinition($id)->getArguments());
        }
        self::assertSame([null], $child->getArguments());
    }

    public function testArgumentObjectsKeepTheirOwnNestingRules()
    {
        $container = new ContainerBuilder();
        $drop = new Reference('absent', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $null = new Reference('absent', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $iterator = new IteratorArgument([$drop, 1, $null]);
        $client = $container->register('client')
            ->setArguments([$iterator, new LazyProxyArgument($null)])
            ->setProperties(['drop' => new ServiceClosureArgument($drop)]);

        (new ResolveInvalidReferencesPass())->process($container);
        self::assertSame([$iterator, null], $client->getArguments());
        self::assertSame([1, null], $iterator->getValues());
        self::assertSame([], $client->getProperties());
    }

    public function testCustomMethodsRunExactlyOnceAfterAnEarlierReplacement()
    {
        $container = new ContainerBuilder();
        $ref = new class('live') extends Reference {
            public int $reads = 0;

            public function __toString(): string
            {
                ++$this->reads;

                return 'missing';
            }

            public function getInvalidBehavior(): int
            {
                return ContainerInterface::NULL_ON_INVALID_REFERENCE;
            }
        };
        $client = new class extends Definition {
            public int $writes = 0;

            public function setProperties(array $properties): static
            {
                ++$this->writes;

                return parent::setProperties($properties);
            }
        };
        $container->register('live');
        $container->setDefinition('client', $client);
        $client->setArguments([new Reference('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE), $ref]);
        (new ResolveInvalidReferencesPass())->process($container);
        self::assertSame([null, null], $client->getArguments());
        self::assertSame(1, $ref->reads);
        self::assertSame(1, $client->writes);
    }

    public function testEmptyArgumentArrayStillResetsItsNextIndex()
    {
        $container = new ContainerBuilder();
        $container->register('empty');
        $arguments = [17 => 'discard'];
        unset($arguments[17]);
        $client = $container->register('client')->setArguments($arguments);
        (new ResolveInvalidReferencesPass())->process($container);

        self::assertSame(['added'], $client->addArgument('added')->getArguments());
    }

    public function testRemovingOnlyTheTailResetsTheNextIndex()
    {
        $container = new ContainerBuilder();
        $drop = new Reference('absent', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $client = $container->register('client')->setProperties([['first'], [$drop], [$drop]]);
        (new ResolveInvalidReferencesPass())->process($container);
        $properties = $client->getProperties();
        $properties[] = ['last'];

        self::assertSame([['first'], ['last']], $properties);
    }

    public function testPhpReferencesKeepTheirWriteThroughBehavior()
    {
        $container = new ContainerBuilder();
        $ref = new Reference('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $client = $container->register('client')->setArguments([&$ref]);
        (new ResolveInvalidReferencesPass())->process($container);
        self::assertNull($ref);
        $ref = 'changed';
        self::assertSame(['changed'], $client->getArguments());
    }

    public function testLazyReferenceIsInitializedOnlyOnce()
    {
        $container = new ContainerBuilder();
        $reads = 0;
        $ref = (new ReflectionClass(Reference::class))->newLazyGhost(static function (Reference $value) use (&$reads) {
            ++$reads;
            $value->__construct('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        });
        $client = $container->register('client')->setArguments([$ref, $ref]);
        (new ResolveInvalidReferencesPass())->process($container);
        self::assertSame(1, $reads);
        self::assertSame([null, null], $client->getArguments());
    }
}
