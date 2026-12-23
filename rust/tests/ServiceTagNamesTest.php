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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class ServiceTagNamesTest extends TestCase
{
    public function testRepeatedTagsLeaveGapsOnlyInTheCompleteList()
    {
        $builder = new ContainerBuilder();
        $builder->register('a')->addTag('same')->addTag('same')->addTag('next');
        $builder->setDefinition('b', new ChildDefinition('a'))->addTag('same')->addTag('last')->addTag('next');

        $tags = $builder->findTags();
        $this->assertSame([0 => 'same', 1 => 'next', 3 => 'last'], $tags);
        $tags[] = 'tail';
        $this->assertSame(4, array_key_last($tags));
        $this->assertSame(['same', 'next', 'last'], $builder->findUnusedTags());
        $builder->findTaggedServiceIds('next');
        $builder->findTaggedServiceIds('next');
        $this->assertSame(['same', 'last'], $builder->findUnusedTags());
    }

    public function testNumericTagKeysRemainIntegersAndQueriesUseStringComparison()
    {
        $builder = new ContainerBuilder();
        $keys = [0, '01', 1, -3, '-0', \PHP_INT_MIN, \PHP_INT_MAX, '', "a\0b", "\xff"];
        foreach ($keys as $index => $key) {
            $builder->register('entry.'.$index)->addTag((string) $key);
        }
        $this->assertSame($keys, $builder->findTags());
        foreach (['0', '1', '-3', (string) \PHP_INT_MIN, "a\0b"] as $used) {
            $builder->findTaggedServiceIds($used);
        }
        $this->assertSame(['01', '-0', \PHP_INT_MAX, '', "\xff"], $builder->findUnusedTags());
        $this->assertSame($keys, $builder->findTags());
    }

    public function testTheNextCallSeesReplacedDefinitionsAndAttributes()
    {
        $builder = new ContainerBuilder();
        $builder->setDefinitions([]);
        $this->assertSame([], $builder->findUnusedTags());
        $definition = $builder->register('a')->setTags(['missing' => null, 'zero' => []]);
        $saved = $builder->findTags();
        $definition->clearTags()->addTag('current');
        $this->assertSame(['missing', 'zero'], $saved);
        $this->assertSame(['current'], $builder->findTags());
        $builder->removeDefinition('a');
        $this->assertSame([], $builder->findUnusedTags());
    }

    public function testQueriesCountEvenWhenTheyPrecedeRegistrationOrThrow()
    {
        $builder = new ContainerBuilder();
        $builder->findTaggedResourceIds('future');
        $builder->register('a')->setAbstract(true)->addTag('future')->addTag('abstract')->addTag('rest');
        try {
            $builder->findTaggedServiceIds('abstract', true);
            $this->fail('Expected the abstract definition to be rejected.');
        } catch (Symfony\Component\DependencyInjection\Exception\InvalidArgumentException) {
        }
        $this->assertSame(['rest'], $builder->findUnusedTags());
        $this->assertSame(['future', 'abstract', 'rest'], $builder->findTags());
    }

    public function testAnOverrideMayChangeTheFollowingDefinitionAndRecordAQuery()
    {
        $builder = new ContainerBuilder();
        $later = new Definition();
        $first = new class($builder, $later) extends Definition {
            public int $reads = 0;

            public function __construct(private ContainerBuilder $builder, private Definition $later)
            {
            }

            public function getTags(): array
            {
                $this->later->addTag('later.'.++$this->reads);
                $this->builder->findTaggedServiceIds('used');

                return ['used' => []];
            }
        };
        $builder->setDefinitions(['first' => $first, 'last' => $later]);
        $this->assertSame(['later.1'], $builder->findUnusedTags());
        $this->assertSame(['used', 'later.1', 'later.2'], $builder->findTags());
        $this->assertSame(2, $first->reads);
    }

    public function testUnusedTagsCallsAnOverriddenListOnceBeforeReadingTheQueries()
    {
        $builder = new class extends ContainerBuilder {
            public int $calls = 0;

            public function findTags(): array
            {
                ++$this->calls;
                $this->findTaggedServiceIds('used');

                return ['used', 'keep', 4 => 'keep', 7 => 'last'];
            }
        };
        $this->assertSame(['keep', 'keep', 'last'], $builder->findUnusedTags());
        $this->assertSame(1, $builder->calls);
    }

    public function testListingKeysDoesNotRetainAttributeObjects()
    {
        $builder = new ContainerBuilder();
        $value = new stdClass();
        $weak = WeakReference::create($value);
        $definition = $builder->register('a')->addTag('first', ['item' => $value]);
        unset($value);
        $names = $builder->findUnusedTags();
        $definition->clearTags();
        $this->assertNull($weak->get());
        $this->assertSame(['first'], $names);
    }

    public function testLazyTagsAreReadAtTheirOriginalPosition()
    {
        $builder = new ContainerBuilder();
        $later = new Definition();
        $definition = (new ReflectionClass(Definition::class))->newLazyGhost(static function (Definition $definition) use ($later) {
            $later->addTag('after');
            $definition->addTag('lazy');
        });
        $builder->setDefinitions(['first' => $definition, 'last' => $later]);

        $this->assertSame(['lazy', 'after'], $builder->findTags());
        $this->assertSame(['lazy', 'after'], $builder->findUnusedTags());
    }
}
