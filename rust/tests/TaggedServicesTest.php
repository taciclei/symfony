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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class TaggedServicesTest extends TestCase
{
    public function testLookupKeepsBinaryNamesAndIntegerKeysInRegistrationOrder()
    {
        $builder = new ContainerBuilder();
        $builder->register('007')->addTag("t\0\xff", ['value' => 1]);
        $builder->register('dropped')->addTag("t\0\xff");
        $builder->register('7')->addTag("t\0\xff", ['value' => 2])->addTag("t\0\xff");
        $builder->registerChild("last\xff", 'parent')->addTag("t\0\xff");
        $builder->removeDefinition('dropped');
        $ids = $builder->findTaggedServiceIds("t\0\xff");
        self::assertSame(['007', 7, "last\xff"], array_keys($ids));
        self::assertSame([['value' => 2], []], $ids[7]);
        self::assertSame([], $builder->findTaggedServiceIds('t'));
    }

    public function testTagValuesKeepReferencesAndArrayCopySemantics()
    {
        $builder = new ContainerBuilder();
        $name = 'before';
        $value = new stdClass();
        $definition = $builder->register('handler')->addTag('label', ['name' => &$name, 'object' => $value]);
        $found = $builder->findTaggedServiceIds('label');
        $found['handler'][0]['name'] = 'after';
        $found['handler'][0]['extra'] = true;
        self::assertSame('after', $name);
        self::assertSame($value, $found['handler'][0]['object']);
        self::assertArrayNotHasKey('extra', $definition->getTag('label')[0]);
    }

    public function testLookupReadsMutationsAfterAMiss()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register('handler');
        self::assertSame([], $builder->findTaggedServiceIds('changed'));
        $definition->addTag('changed');
        self::assertSame(['handler' => [[]]], $builder->findTaggedServiceIds('changed'));
        $definition->addTag('container.excluded');
        self::assertSame([], $builder->findTaggedServiceIds('changed'));
        $definition->clearTag('container.excluded')->setTags(['changed' => []]);
        self::assertSame(['handler' => []], $builder->findTaggedServiceIds('changed'));
        self::assertSame([], $builder->findUnusedTags());
    }

    public function testNumericTagsAndDuplicateNamesKeepTheirOriginalOffsets()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->addTag('7')->addTag('name');
        $builder->register('second')->addTag('name')->addTag('07')->addTag('7');
        self::assertSame([0 => 7, 1 => 'name', 3 => '07'], $builder->findTags());
        self::assertSame(['first' => [[]], 'second' => [[]]], $builder->findTaggedServiceIds('7'));
        self::assertSame(['name', '07'], $builder->findUnusedTags());
    }

    public function testExcludedDefinitionsDoNotCauseAnAbstractServiceFailure()
    {
        $builder = new ContainerBuilder();
        $builder->register('skip')->setAbstract(true)->addResourceTag('handler');
        $builder->register('keep')->addTag('handler');
        self::assertSame(['keep' => [[]]], $builder->findTaggedServiceIds('handler', true));
        self::assertSame([], $builder->findTaggedServiceIds('container.excluded', true));
    }

    public function testFailedLookupMarksTheTagUsedBeforeThrowing()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->addTag('handler')->addTag('unused');
        $abstract = $builder->register('abstract')->addTag('handler')->setAbstract(true);
        try {
            $builder->findTaggedServiceIds('handler', true);
            self::fail('Expected an abstract service error.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('The service "abstract" tagged "handler" must not be abstract.', $e->getMessage());
        }
        self::assertSame(['unused'], $builder->findUnusedTags());
        $abstract->setAbstract(false);
        self::assertSame(['first', 'abstract'], array_keys($builder->findTaggedServiceIds('handler', true)));
    }

    public function testOverriddenAccessorsCanChangeTheNextDefinition()
    {
        $builder = new ContainerBuilder();
        $second = new Definition();
        $first = new class($second) extends Definition {
            public int $reads = 0;

            public function __construct(private Definition $other)
            {
                parent::__construct();
            }

            public function getTag(string $name): array
            {
                ++$this->reads;
                $this->other->addTag($name, ['source' => 'dynamic']);

                return parent::getTag($name);
            }
        };
        $builder->setDefinition('first', $first)->addTag('handler');
        $builder->setDefinition('second', $second);
        self::assertSame(['first' => [[]], 'second' => [['source' => 'dynamic']]], $builder->findTaggedServiceIds('handler'));
        self::assertSame(1, $first->reads);
    }

    public function testCustomBuilderIsReadOnceAndInItsOwnOrder()
    {
        $builder = new class extends ContainerBuilder {
            public int $reads = 0;

            public function getDefinitions(): array
            {
                ++$this->reads;

                return array_reverse(parent::getDefinitions(), true);
            }
        };
        $builder->register('a')->addTag('service');
        $builder->register('b')->addTag('service');
        $before = $builder->reads;
        self::assertSame(['b', 'a'], array_keys($builder->findTaggedServiceIds('service')));
        self::assertSame(1, $builder->reads - $before);
    }

    public function testResourceParameterResolutionCanAddALaterMatch()
    {
        $next = new Definition('Later');
        $bag = new class($next) extends ParameterBag {
            public function __construct(private Definition $next)
            {
                parent::__construct();
            }

            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                if ('First' === $value) {
                    $this->next->addResourceTag('role');
                }

                return parent::resolveValue($value, $resolving);
            }
        };
        $builder = new ContainerBuilder($bag);
        $builder->register('first', 'First')->addResourceTag('role');
        $builder->setDefinition('next', $next);
        self::assertSame(['first', 'next'], array_keys($builder->findTaggedResourceIds('role')));
        self::assertSame([], $builder->findTaggedServiceIds('role'));
    }

    public function testResourceWritesBeforeAnErrorRemainVisible()
    {
        $builder = new ContainerBuilder(new ParameterBag(['type' => 'Resolved']));
        $first = $builder->register('first', '%type%')->addResourceTag('role');
        $builder->register('invalid', 'Other')->addTag('role');
        try {
            $builder->findTaggedResourceIds('role');
            self::fail('Expected the missing resource marker to be reported.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('"invalid"', $e->getMessage());
        }
        self::assertSame('Resolved', $first->getClass());
        self::assertSame(['container.excluded'], $builder->findUnusedTags());
    }
}
