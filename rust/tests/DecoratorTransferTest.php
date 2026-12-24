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
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class DecoratorTransferTest extends TestCase
{
    private const PARAMETER = 'container.behavior_describing_tags';

    public function testBehaviorOrderAndRoleCollisionsAcrossNestedDecorators()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter(self::PARAMETER, [4 => 'logger', 9 => 'missing', 15 => 'proxy', 23 => 'logger']);
        $original = $builder->register('storage')->setTags(['proxy' => ['lazy'], 'role' => ['old'], 'logger' => [], 'another' => []]);
        $outer = $builder->register('outer')->setDecoratedService('middle', null, 50)->setTags(['last' => []]);
        $middle = $builder->register('middle')->setDecoratedService('storage')->setTags(['role' => ['new'], 'proxy' => ['own']]);

        (new DecoratorServicePass())->process($builder);

        $this->assertSame(['logger' => [], 'proxy' => ['lazy']], $original->getTags());
        $this->assertSame(['own'], $middle->getTag('proxy'));
        $this->assertFalse($middle->hasTag('role'));
        $this->assertSame(['role', 'another', 'last', 'container.decorator'], array_keys($outer->getTags()));
        $this->assertSame(['new'], $outer->getTag('role'));
    }

    public function testBinaryNumericAndNullValuesKeepPhpKeySemantics()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter(self::PARAMETER, ['0', 0, "b\0\xff", '01', -3, 'missing', 'null']);
        $snapshot = [8 => ['first'], '01' => [], -3 => false, 0 => 'zero', "b\0\xff" => ['bin'], 'null' => null, 20 => ['second']];
        $inner = $builder->register('storage')->setTags($snapshot);
        $outer = $builder->register('outer')->setDecoratedService('storage')->setTags([6 => 'third']);
        (new DecoratorServicePass())->process($builder);

        $this->assertSame([0 => 'zero', "b\0\xff" => ['bin'], '01' => [], -3 => false], $inner->getTags());
        $this->assertSame([['first'], 'null' => null, ['second'], 'third'], array_slice($outer->getTags(), 0, -1, true));
        $this->assertSame([8, '01', -3, 0, "b\0\xff", 'null', 20], array_keys($snapshot));
    }

    public function testPackedListsKeepTheOriginalIndicesOnlyOnTheInnerService()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter(self::PARAMETER, [3, 1, 1, 2]);
        $source = ['zero', 'one', 'two', 'three', 'four'];
        unset($source[2]);
        $inner = $builder->register('storage')->setTags($source);
        $outer = $builder->register('outer')->setDecoratedService('storage');
        (new DecoratorServicePass())->process($builder);

        $this->assertSame([3 => 'three', 1 => 'one'], $inner->getTags());
        $this->assertSame(['zero', 'four'], array_slice($outer->getTags(), 0, -1, true));
    }

    public function testRetainedValuesAreReadByValueAndRolesKeepReferences()
    {
        $builder = new ContainerBuilder();
        $tag = 'proxy';
        $value = ['initial'];
        $builder->setParameter(self::PARAMETER, ['first', &$tag]);
        $inner = $builder->register('storage')->setTags(['first' => [], 'proxy' => &$value, 'role' => &$value]);
        $outer = $builder->register('outer')->setDecoratedService('storage');
        (new DecoratorServicePass())->process($builder);
        $value = ['changed'];

        $this->assertSame(['first' => [], 'proxy' => ['initial']], $inner->getTags());
        $this->assertSame(['changed'], $outer->getTag('role'));
    }

    public function testInvalidNameAfterAMatchNeverCommitsAPartialTransfer()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter(self::PARAMETER, ['proxy', new stdClass()]);
        $inner = $builder->register('storage')->addTag('proxy')->addTag('role');
        $outer = $builder->register('outer')->setDecoratedService('storage');
        try {
            (new DecoratorServicePass())->process($builder);
            $this->fail('An object cannot be used as a tag key.');
        } catch (TypeError $e) {
            $this->assertStringContainsString('offset', $e->getMessage());
        }

        $this->assertSame(['proxy' => [[]], 'role' => [[]]], $inner->getTags());
        $this->assertSame([], $outer->getTags());
        $this->assertSame($inner, $builder->getDefinition('outer.inner'));
    }

    public function testOuterGetterCanChangeTheSourceBeforeTheOuterWriteThrows()
    {
        $builder = new ContainerBuilder();
        $inner = $builder->register('storage')->addTag('proxy')->addTag('role');
        $outer = new class extends Definition {
            public Definition $source;
            public array $events = [];

            public function getTags(): array
            {
                $this->events[] = 'read';
                $this->source->setTags(['changed' => []]);

                return ['custom' => []];
            }

            public function setTags(array $tags): static
            {
                $this->events[] = $tags;

                throw new LogicException('outer write');
            }
        };
        $outer->source = $inner;
        $builder->setDefinition('outer', $outer->setDecoratedService('storage'));
        try {
            (new DecoratorServicePass())->process($builder);
            $this->fail('The outer write must run.');
        } catch (LogicException $e) {
            $this->assertSame('outer write', $e->getMessage());
        }

        $this->assertSame(['read', ['role' => [[]], 'custom' => []]], $outer->events);
        $this->assertSame(['changed' => []], $inner->getTags());
    }

    public function testTheOuterWriteSurvivesAnInnerFailure()
    {
        $builder = new ContainerBuilder();
        $inner = new class extends Definition {
            public function setTags(array $tags): static
            {
                throw new LogicException(implode(',', array_keys($tags)));
            }
        };
        $builder->setDefinition('storage', $inner->addTag('proxy')->addTag('role'));
        $outer = $builder->register('outer')->setDecoratedService('storage');
        try {
            (new DecoratorServicePass())->process($builder);
            $this->fail('The inner write must run.');
        } catch (LogicException $e) {
            $this->assertSame('proxy', $e->getMessage());
        }

        $this->assertSame(['role' => [[]]], $outer->getTags());
        $this->assertSame(['proxy' => [[]], 'role' => [[]]], $inner->getTags());
        $this->assertFalse($builder->hasAlias('storage'));
    }

    public function testDefaultBehaviorTagsLeaveTheLocatorOnTheInnerService()
    {
        $builder = new ContainerBuilder();
        $inner = $builder->register('storage')->addTag('container.service_subscriber.locator')->addTag('kernel.event_listener');
        $outer = $builder->register('outer')->setDecoratedService('storage');
        (new DecoratorServicePass())->process($builder);

        $this->assertSame(['container.service_subscriber.locator' => [[]]], $inner->getTags());
        $this->assertSame([[]], $outer->getTag('kernel.event_listener'));
    }
}
