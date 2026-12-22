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
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AutowireAsDecoratorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;

final class DecoratorAttributesTest extends TestCase
{
    public function testAbstractAndExcludedChildrenStillParticipate()
    {
        $builder = new ContainerBuilder();
        $service = (new ChildDefinition('parent'))->setClass(DecoratorTarget::class)
            ->setAbstract(true)->setAutowired(true)->addTag('container.excluded')
            ->addTag('container.decoration_order', ['within' => ['earlier']]);
        $builder->setDefinition('service', $service);
        $ignored = $builder->register('ignored', DecoratorTarget::class)->setAutowired(true)->addTag('container.ignore_attributes');
        $plain = $builder->register('plain', DecoratorTarget::class);
        (new AutowireAsDecoratorPass())->process($builder);
        self::assertSame($service, $builder->getDefinition('service'));
        self::assertSame(['handler', null, 3], $service->getDecoratedService());
        self::assertSame([['within' => ['earlier']]], $service->getTag('container.decoration_order'));
        self::assertNull($ignored->getDecoratedService());
        self::assertNull($plain->getDecoratedService());
    }

    public function testMixedAttributesApplyServicesBeforeTagTemplates()
    {
        $builder = new ContainerBuilder();
        foreach (['a', 'b'] as $id) {
            $builder->register($id, MixedDecoratorTarget::class)->setAutowired(true)->addTag('container.decoration_order', ['within' => ['earlier']]);
        }
        (new AutowireAsDecoratorPass())->process($builder);
        self::assertSame(['service_container', '.decorator.first.a', '.decorator.second.a', '.tag_decorator.worker.a', '.decorator.first.b', '.decorator.second.b', '.tag_decorator.worker.b'], array_keys($builder->getDefinitions()));
        foreach (['a', 'b'] as $id) {
            $first = $builder->getDefinition('.decorator.first.'.$id);
            $second = $builder->getDefinition('.decorator.second.'.$id);
            $tag = $builder->getDefinition('.tag_decorator.worker.'.$id);
            self::assertNotSame($first, $second);
            self::assertSame(['first', null, 0, ContainerInterface::NULL_ON_INVALID_REFERENCE], $first->getDecoratedService());
            self::assertSame([['within' => ['0'], 'around' => [42 => 'other'], 'priority' => null, 'alias' => $id]], $first->getTag('container.decoration_order'));
            self::assertSame([['within' => ['earlier']], ['alias' => $id]], $second->getTag('container.decoration_order'));
            self::assertSame([['decorates_tag' => 'worker', 'priority' => -1, 'on_invalid' => ContainerInterface::IGNORE_ON_INVALID_REFERENCE]], $tag->getTag('container.tag_decorator'));
            self::assertSame([['around' => [''], 'alias' => $id]], $tag->getTag('container.decoration_order'));
            self::assertTrue($tag->hasTag('container.excluded'));
        }
    }

    public function testDuplicateTargetsKeepTheFinalCloneAtTheOriginalPosition()
    {
        $builder = new ContainerBuilder();
        $source = $builder->register('01', DuplicateDecoratorTarget::class)->setAutowired(true);
        (new AutowireAsDecoratorPass())->process($builder);
        self::assertFalse($builder->hasDefinition('01'));
        $result = $builder->getDefinition('.decorator.duplicate.01');
        self::assertNotSame($source, $result);
        self::assertSame(['duplicate', null, 9], $result->getDecoratedService());
        self::assertSame([['alias' => '01']], $result->getTag('container.decoration_order'));
    }

    public function testAttributeConstructorMayEnableTheNextDefinition()
    {
        $builder = new ContainerBuilder();
        $builder->register('first', CustomDecoratorTarget::class)->setAutowired(true);
        $later = $builder->register('later', CustomDecoratorTarget::class);
        $calls = 0;
        CallbackDecorator::$callback = static function () use ($later, &$calls) {
            $later->setAutowired(true);

            return ++$calls;
        };
        try {
            (new AutowireAsDecoratorPass())->process($builder);
        } finally {
            CallbackDecorator::$callback = null;
        }
        self::assertSame(2, $calls);
        self::assertSame(['custom', null, 1], $builder->getDefinition('first')->getDecoratedService());
        self::assertSame(['custom', null, 2], $later->getDecoratedService());
    }

    public function testCustomDefinitionAndReflectionCallbacksRemainObservable()
    {
        $definition = new class(DecoratorTarget::class) extends Definition {
            public int $checks = 0;

            public function hasTag(string $name): bool
            {
                ++$this->checks;

                return parent::hasTag($name);
            }
        };
        $builder = new class extends ContainerBuilder {
            public array $lookups = [];

            public function getReflectionClass(?string $class, bool $throw = true): ?ReflectionClass
            {
                return new class($class, $this) extends ReflectionClass {
                    public function __construct(string $class, private ContainerBuilder $builder)
                    {
                        parent::__construct($class);
                    }

                    public function getAttributes(?string $name = null, int $flags = 0): array
                    {
                        $this->builder->lookups[] = [$name, $flags];

                        return parent::getAttributes($name, $flags);
                    }
                };
            }
        };
        $builder->setDefinition('custom', $definition->setAutowired(true));
        $builder->register('next', DecoratorTarget::class)->setAutowired(true);
        (new AutowireAsDecoratorPass())->process($builder);
        self::assertSame(1, $definition->checks);
        $filters = [[AsDecorator::class, ReflectionAttribute::IS_INSTANCEOF], [AsTagDecorator::class, ReflectionAttribute::IS_INSTANCEOF]];
        self::assertSame([...$filters, ...$filters], $builder->lookups);
    }

    public function testRepeatedNonRepeatableTagsFailAfterOrdinaryClones()
    {
        $builder = new ContainerBuilder();
        $original = $builder->register('template', RepeatedTagDecoratorTarget::class)->setAutowired(true);
        try {
            (new AutowireAsDecoratorPass())->process($builder);
            self::fail('Repeated tag attributes must be validated by PHP.');
        } catch (Error $e) {
            self::assertStringContainsString('must not be repeated', $e->getMessage());
        }
        self::assertSame($original, $builder->getDefinition('template'));
        self::assertTrue($builder->hasDefinition('.decorator.first.template'));
        self::assertFalse($builder->hasDefinition('.tag_decorator.first.template'));
    }

    public function testLazyDefinitionCanChangeItsOwnEligibility()
    {
        $builder = new ContainerBuilder();
        $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function (Definition $definition) {
            $definition->setClass(DecoratorTarget::class)->setAutowired(true);
        });
        $builder->setDefinition('lazy', $ghost);
        (new AutowireAsDecoratorPass())->process($builder);
        self::assertSame(['handler', null, 3], $ghost->getDecoratedService());
    }
}

#[AsDecorator('handler', priority: 3)]
final class DecoratorTarget
{
}

#[AsTagDecorator('worker', priority: -1, onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE, around: '')]
#[AsDecorator('first', onInvalid: ContainerInterface::NULL_ON_INVALID_REFERENCE, within: '0', around: [42 => 'other'])]
#[AsDecorator('second', within: [])]
final class MixedDecoratorTarget
{
}

#[AsDecorator('duplicate')]
#[AsDecorator('duplicate', priority: 9)]
final class DuplicateDecoratorTarget
{
}

#[Attribute(Attribute::TARGET_CLASS)]
final class CallbackDecorator extends AsDecorator
{
    public static ?Closure $callback = null;

    public function __construct()
    {
        parent::__construct('custom', (self::$callback)());
    }
}

#[CallbackDecorator]
final class CustomDecoratorTarget
{
}

#[AsTagDecorator('first')]
#[AsDecorator('first')]
#[AsTagDecorator('second')]
final class RepeatedTagDecoratorTarget
{
}
