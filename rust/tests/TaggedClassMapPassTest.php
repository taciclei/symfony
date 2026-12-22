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
use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedClassMapArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class TaggedClassMapPassTest extends TestCase
{
    public function testOccurrenceBreaksTiesBeforeRegistrationOrder()
    {
        $builder = new ContainerBuilder();
        $builder->register('a', 'First')->addResourceTag('item', ['key' => 'first'])->addResourceTag('item', ['key' => 'same']);
        $builder->register('b', 'Second')->addResourceTag('item', ['key' => 'same'])->addResourceTag('item', ['key' => 'last']);
        $map = new TaggedClassMapArgument('item', 'key');
        $builder->register('reader')->addArgument($map);
        (new ResolveTaggedClassMapArgumentPass())->process($builder);

        self::assertSame(['first' => 'First', 'same' => 'Second', 'last' => 'Second'], $map->getValues());
    }

    public function testResolvedNumericKeysCollideButPaddedAndBinaryKeysRemainDistinct()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('index', 7);
        foreach (['7', '%index%', '007', "7\0", -3] as $i => $key) {
            $builder->register('source.'.$i, 'Resource'.$i)->addResourceTag('item', ['key' => $key, 'priority' => $i]);
        }
        $map = new TaggedClassMapArgument('item', 'key');
        $builder->register('reader')->setProperty('map', $map);
        (new ResolveTaggedClassMapArgumentPass())->process($builder);

        $classes = $map->getValues();
        $classes[] = 'Next';
        self::assertSame([-3 => 'Resource4', "7\0" => 'Resource3', '007' => 'Resource2', 7 => 'Resource1', 8 => 'Next'], $classes);
    }

    public function testConstraintsAreAppliedBeforeDeduplication()
    {
        $builder = new ContainerBuilder();
        $builder->register('first', 'First')->addResourceTag('item', ['key' => 'k']);
        $builder->register('second', 'Second')->addResourceTag('item', ['key' => 'k', 'before' => 'first']);
        $builder->register('reader')->addArgument($map = new TaggedClassMapArgument('item', 'key'));
        (new ResolveTaggedClassMapArgumentPass())->process($builder);

        self::assertSame(['k' => 'Second'], $map->getValues());
    }

    public function testNonIntegerPrioritiesUsePhpComparison()
    {
        $builder = new ContainerBuilder();
        $builder->register('a', 'First')->addResourceTag('item', ['key' => true, 'priority' => 1.5]);
        $builder->register('b', 'Second')->addResourceTag('item', ['key' => 1, 'priority' => '2e0']);
        $builder->register('reader')->addArgument($map = new TaggedClassMapArgument('item', 'key'));
        (new ResolveTaggedClassMapArgumentPass())->process($builder);

        self::assertSame([1 => 'Second'], $map->getValues());
    }

    public function testResolvingAnIndexCanIntroduceANestedMapInALaterRoot()
    {
        $bag = new class extends ParameterBag {
            public Definition $later;
            public TaggedClassMapArgument $other;

            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                if ('%index%' === $value) {
                    $this->later->setProperty('map', new IteratorArgument([new Definition(null, [$this->other])]));
                }

                return parent::resolveValue($value, $resolving);
            }
        };
        $builder = new ContainerBuilder($bag);
        $builder->setParameter('index', 'one');
        $builder->register('a', 'First')->addResourceTag('item', ['key' => '%index%']);
        $builder->register('b', 'Second')->addResourceTag('next');
        $builder->register('reader')->addArgument($map = new TaggedClassMapArgument('item', 'key'));
        $bag->later = $builder->register('42');
        $bag->other = new TaggedClassMapArgument('next');
        $builder->register('excluded')->addTag('container.excluded');
        $pass = new ResolveTaggedClassMapArgumentPass();
        $pass->process($builder);

        self::assertSame(['one' => 'First'], $map->getValues());
        self::assertSame(['Second' => 'Second'], $bag->other->getValues());
        self::assertSame('42', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testInvalidIndexLeavesTheMapIntactAndThePassReusable()
    {
        $builder = new ContainerBuilder();
        $source = $builder->register('a', 'First')->addResourceTag('item', ['key' => ['invalid']]);
        $builder->register('reader')->addArgument($map = new TaggedClassMapArgument('item', 'key'));
        $map->setValues(['old' => 'Original']);
        $pass = new ResolveTaggedClassMapArgumentPass();
        try {
            $pass->process($builder);
            self::fail('Expected an invalid array key.');
        } catch (TypeError $e) {
            self::assertSame(['old' => 'Original'], $map->getValues());
            self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        }

        $source->clearTag('item')->addResourceTag('item', ['key' => 'fixed']);
        $pass->process($builder);
        self::assertSame(['fixed' => 'First'], $map->getValues());
    }
}
