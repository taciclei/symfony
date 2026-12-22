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
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DependencyInjection\TypedReference;

final class LocatorTagsTest extends TestCase
{
    public function testListInheritsAndSortsReferenceNames()
    {
        $z = new Reference('z');
        $a = new TypedReference('a', 'Catalog');
        $entries = $this->resolve([$z, $a]);
        self::assertSame(['a', 'z'], array_keys($entries));
        self::assertSame([$a], $entries['a']->getValues());
        self::assertSame([$z], $entries['z']->getValues());
    }

    public function testDuplicateReferencesRetainPositionAndLastValue()
    {
        $last = new TypedReference('z', 'Catalog');
        $entries = $this->resolve([new Reference('z'), new Reference('a'), $last]);
        self::assertSame(['z', 'a'], array_keys($entries));
        self::assertSame([$last], $entries['z']->getValues());
    }

    public function testStringKeysDoNotConsumeTheNextPosition()
    {
        $replacement = new Reference('other');
        $entries = $this->resolve(['z' => $replacement, 0 => new Reference('z'), 'item' => $replacement, 1 => new Reference('catalog')]);
        self::assertSame(['z', 'item', 'catalog'], array_keys($entries));
        self::assertSame('z', (string) $entries['z']->getValues()[0]);
        self::assertSame([$replacement], $entries['item']->getValues());
    }

    public function testAnIntegerGapPermanentlyDisablesInheritance()
    {
        $entries = $this->resolve([0 => new Reference('z'), 4 => new Reference('four'), 1 => new Reference('one'), -1 => new Reference('negative')]);
        self::assertSame(['z', 4, 1, -1], array_keys($entries));
        self::assertSame('one', (string) $entries[1]->getValues()[0]);
    }

    public function testAliasesFollowPhpArrayKeyRules()
    {
        $entries = $this->resolve([new Reference('007'), new Reference('7'), new Reference('-2'), new Reference("b\0\xff")]);
        self::assertArrayHasKey('007', $entries);
        self::assertArrayHasKey(7, $entries);
        self::assertArrayHasKey(-2, $entries);
        self::assertArrayHasKey("b\0\xff", $entries);
    }

    public function testAlreadyWrappedArgumentsRetainIdentityAndIndex()
    {
        $wrapped = new ServiceClosureArgument(new Reference('catalog'));
        $entries = $this->resolve([$wrapped, new Reference('other')]);
        self::assertSame([0, 1], array_keys($entries));
        self::assertSame($wrapped, $entries[0]);
    }

    public function testCustomStringConversionCanMutateALaterReference()
    {
        $last = new LocatorTagReference('old');
        $first = new LocatorTagReference('first');
        $first->later = $last;
        $entries = $this->resolve([$first, $last]);
        self::assertSame(['changed', 'first'], array_keys($entries));
        self::assertSame([$last], $entries['changed']->getValues());
    }

    public function testAnUntaggedDefinitionCanContainLocatorsInsideBindings()
    {
        $builder = new ContainerBuilder();
        $bound = new BoundArgument(new ServiceLocatorArgument(['catalog' => new Reference('repo')]));
        $item = $builder->register('controller')->setBindings(['$locator' => $bound]);
        (new ServiceLocatorTagPass())->process($builder);
        $ref = $item->getBindings()['$locator']->getValues()[0];
        self::assertInstanceOf(Reference::class, $ref);
        self::assertTrue($builder->hasDefinition((string) $ref));
        self::assertSame(['catalog'], array_keys($builder->getDefinition((string) $ref)->getArgument(0)));
    }

    public function testUntaggedDefinitionsStillReceiveTheirBindings()
    {
        $builder = new ContainerBuilder();
        $item = new class extends Definition {
            public int $updates = 0;

            public function setBindings(array $bindings): static
            {
                ++$this->updates;

                return parent::setBindings($bindings);
            }
        };
        $builder->setDefinition('controller', $item);
        (new ServiceLocatorTagPass())->process($builder);
        self::assertSame(1, $item->updates);
    }

    public function testErrorUsesTheCurrentServiceAndAllowsPassReuse()
    {
        $builder = new ContainerBuilder();
        $item = $builder->register('invalid')->addTag('container.service_locator');
        $pass = new ServiceLocatorTagPass();
        try {
            $pass->process($builder);
            self::fail('Expected an invalid locator definition.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('service "invalid"', $e->getMessage());
        }
        $item->setArguments([[]]);
        $pass->process($builder);
        self::assertSame([], $item->getArgument(0));
        self::assertSame(ServiceLocator::class, $item->getClass());
    }

    private function resolve(array $values): array
    {
        $builder = new ContainerBuilder();
        $item = $builder->register('locator')->addTag('container.service_locator')->setArguments([$values]);
        (new ServiceLocatorTagPass())->process($builder);

        return $item->getArgument(0);
    }
}

final class LocatorTagReference extends Reference
{
    public ?self $later = null;
    public ?string $alias = null;

    public function __toString(): string
    {
        if ($this->later) {
            $this->later->alias = 'changed';
        }

        return $this->alias ?? parent::__toString();
    }
}
