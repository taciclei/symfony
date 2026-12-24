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
use Symfony\Component\DependencyInjection\Compiler\AutoAliasServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\EmptyParameterValueException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ParameterCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class AutoAliasesTest extends TestCase
{
    public function testNestedFormatsAndAliasesKeepTheOriginalVisibility()
    {
        $container = new ContainerBuilder();
        $container->setParameter('db', 'mysql');
        $container->setParameter('operation', 'read');
        $container->setParameter('target', '%db%.%operation%');
        $container->register('mysql.read');
        $container->register('primary')->setPublic(true)->addTag('auto_alias', ['format' => '%target%']);
        $container->register('secondary')->addTag('auto_alias', ['format' => 'primary']);
        $container->register('third')->addTag('auto_alias', ['format' => '%db%.%operation%']);
        (new AutoAliasServicePass())->process($container);

        self::assertTrue($container->getAlias('primary')->isPublic());
        self::assertFalse($container->getAlias('secondary')->isPublic());
        self::assertSame('primary', (string) $container->getAlias('secondary'));
        self::assertSame('mysql.read', (string) $container->getAlias('third'));
        self::assertSame($container->getDefinition('mysql.read'), $container->findDefinition('secondary'));
        self::assertFalse($container->hasDefinition('primary'));
    }

    public function testZeroBinaryAndEscapedNamesAreNotNormalized()
    {
        $container = new ContainerBuilder();
        $container->setParameter('zero', '0');
        $container->setParameter('suffix', "\xff");
        $container->register('0');
        $container->register("%%role%%.\xff");
        $container->register('numeric')->addTag('auto_alias', ['format' => '%zero%']);
        $container->register('escaped')->addTag('auto_alias', ['format' => '%%role%%.%suffix%']);
        (new AutoAliasServicePass())->process($container);

        self::assertSame('0', (string) $container->getAlias('numeric'));
        self::assertSame("%%role%%.\xff", (string) $container->getAlias('escaped'));
    }

    public function testMultipleTagsSeeTheFirstRemoval()
    {
        $container = new ContainerBuilder();
        $container->register('one');
        $container->setAlias('two', 'one');
        $container->register('source')
            ->addTag('auto_alias', ['format' => 'missing'])
            ->addTag('auto_alias', ['format' => 'one'])
            ->addTag('auto_alias', ['format' => 'two']);

        try {
            (new AutoAliasServicePass())->process($container);
            self::fail('The second match must observe the removal of its source.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('source', $e->getId());
            self::assertSame('one', (string) $container->getAlias('source'));
        }
    }

    public function testAVisibilityGetterCanChangeTheTargetOfTheNextTag()
    {
        $container = new ContainerBuilder();
        $container->register('first');
        $container->register('second');
        $container->setParameter('name', 'first');
        $definition = new class($container) extends Definition {
            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct();
            }

            public function isPublic(): bool
            {
                $this->builder->setParameter('name', 'second');

                return true;
            }
        };
        $container->setDefinition('a', $definition)->addTag('auto_alias', ['format' => '%name%']);
        $container->register('b')->addTag('auto_alias', ['format' => '%name%']);
        (new AutoAliasServicePass())->process($container);

        self::assertSame('first', (string) $container->getAlias('a'));
        self::assertSame('second', (string) $container->getAlias('b'));
    }

    public function testCustomParameterAndContainerCallsKeepTheirOrder()
    {
        $bag = new class extends ParameterBag {
            public array $calls = [];

            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                $this->calls[] = $value;

                return 'redirect.'.$value;
            }
        };
        $container = new class($bag) extends ContainerBuilder {
            public array $calls = [];

            public function hasDefinition(string $id): bool
            {
                $this->calls[] = 'definition.'.$id;

                return parent::hasDefinition($id);
            }

            public function hasAlias(string $id): bool
            {
                $this->calls[] = 'alias.'.$id;

                return parent::hasAlias($id);
            }
        };
        $container->register('redirect.real');
        $container->register('source')->addTag('auto_alias', ['format' => 'missing'])->addTag('auto_alias', ['format' => 'real']);
        $container->calls = [];
        (new AutoAliasServicePass())->process($container);

        self::assertSame(['missing', 'real'], $bag->calls);
        self::assertSame(['definition.redirect.missing', 'alias.redirect.missing', 'definition.redirect.real'], $container->calls);
        self::assertSame('redirect.real', (string) $container->getAlias('source'));
    }

    public function testInvalidSelfReferencePreservesTheDefinition()
    {
        $container = new ContainerBuilder();
        $source = $container->register('source')->addTag('auto_alias', ['format' => 'source']);

        try {
            (new AutoAliasServicePass())->process($container);
            self::fail('An alias must not reference itself.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('circular reference', $e->getMessage());
            self::assertSame($source, $container->getDefinition('source'));
        }
    }

    public function testCircularParametersAreReportedAfterEarlierChanges()
    {
        $container = new ContainerBuilder();
        $container->setParameter('key', '%cycle%');
        $container->setParameter('cycle', '%key%');
        $container->register('first')->addTag('auto_alias', ['format' => 'second']);
        $container->register('second')->addTag('auto_alias', ['format' => '%key%.service']);

        try {
            (new AutoAliasServicePass())->process($container);
            self::fail('A parameter cycle must throw.');
        } catch (ParameterCircularReferenceException) {
            self::assertSame('second', (string) $container->getAlias('first'));
            self::assertTrue($container->hasDefinition('second'));
        }
    }

    public function testARequiredParameterStillReportsAnEmptyValue()
    {
        $bag = new ParameterBag(['key' => '']);
        $bag->cannotBeEmpty('key', 'A target is required.');
        $container = new ContainerBuilder($bag);
        $container->register('item')->addTag('auto_alias', ['format' => '%key%']);

        $this->expectException(EmptyParameterValueException::class);
        $this->expectExceptionMessage('A target is required.');
        (new AutoAliasServicePass())->process($container);
    }
}
