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
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveAutowireInlineAttributesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\DependencyInjection\Reference;

final class AutowireInlineTest extends TestCase
{
    public function testNamedArgumentsOverridePositionsAndOnlyPositionalEmptyStringsArePlaceholders()
    {
        $builder = new ContainerBuilder();
        $explicit = new AutowireInline(ArrayObject::class);
        $service = $builder->register('example', InlineConsumer::class)->setAutowired(true)
            ->setArguments([0 => '', 1 => $explicit, '$second' => '', 2 => null]);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertEquals([0 => new Reference('.autowire_inline.example.1'), 1 => $explicit, '$second' => '', 2 => null], $service->getArguments());
        self::assertSame(stdClass::class, $builder->getDefinition('.autowire_inline.example.1')->getClass());
        self::assertFalse($builder->hasDefinition('.autowire_inline.example.2'));
    }

    public function testChildIndicesAndNamedAttributesWriteBackByName()
    {
        $builder = new ContainerBuilder();
        $child = (new ChildDefinition('parent'))->setClass(InlineConsumer::class)->setAutowired(true);
        $attribute = new AutowireInline(ArrayObject::class);
        $child->replaceArgument(0, null)->replaceArgument(1, $attribute)->replaceArgument(2, '')->replaceArgument('$third', $attribute);
        $builder->setDefinition('child', $child);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertSame($attribute, $child->getArguments()['index_1']);
        self::assertSame('.autowire_inline.child.1', (string) $child->getArgument('$second'));
        self::assertSame('.autowire_inline.child.2', (string) $child->getArgument('$third'));
        self::assertSame(ArrayObject::class, $builder->getDefinition('.autowire_inline.child.2')->getClass());
    }

    public function testNestedServicesAndSettersShareTheCounterAndResolveParameters()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('inline.value', 'resolved');
        $service = $builder->register('owner', InlineOuter::class)->setAutowired(true)
            ->addMethodCall('missing')
            ->addMethodCall('configure', [], true);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertSame('.autowire_inline.owner.1', (string) $service->getArgument(0));
        self::assertSame('.autowire_inline.owner.2', (string) $builder->getDefinition('.autowire_inline.owner.1')->getArgument(0));
        self::assertSame(['resolved'], $builder->getDefinition('.autowire_inline.owner.2')->getArguments());
        self::assertEquals([['missing', []], ['configure', [new Reference('.autowire_inline.owner.3')], true]], $service->getMethodCalls());
    }

    public function testIgnoredRootsStillVisitChildrenAndExcludedRootsSkipTheEntireTree()
    {
        $builder = new ContainerBuilder();
        $initial = $builder->register('initial', InlineInner::class)->setAutowired(true)->setAbstract(true);
        $builder->setParameter('inline.value', 'ok');
        $inside = (new Definition(InlineInner::class))->setAutowired(true);
        $outside = clone $inside;
        $builder->register('ignored', InlineConsumer::class)->setAutowired(true)->addTag('container.ignore_attributes')->setProperties(['service' => $inside]);
        $builder->register('excluded', InlineConsumer::class)->setAutowired(true)->addTag('container.excluded')->setArguments([$outside]);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertSame('.autowire_inline.initial.1', (string) $initial->getArgument(0));
        self::assertSame('.autowire_inline.ignored.2', (string) $inside->getArgument(0));
        self::assertSame([], $builder->getDefinition('ignored')->getArguments());
        self::assertSame([], $outside->getArguments());
    }

    public function testAttributeCallbacksCanChangeLaterArgumentsAndRoots()
    {
        $builder = new ContainerBuilder();
        $later = new Definition(InlineConsumer::class);
        $slot = null;
        $first = new class(stdClass::class) extends AutowireInline {
            public Closure $update;

            public function buildDefinition(mixed $value, ?string $type, ReflectionParameter $parameter): Definition
            {
                ($this->update)();

                return new Definition(stdClass::class);
            }
        };
        $first->update = static function () use ($later, &$slot) {
            $later->setAutowired(true);
            $slot = new AutowireInline(ArrayObject::class);
        };
        $initial = $builder->register('initial', InlineConsumer::class)->setAutowired(true)->setArguments([$first, &$slot, null]);
        $builder->setDefinition('later', $later);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertSame('.autowire_inline.initial.2', (string) $initial->getArgument(1));
        self::assertSame(ArrayObject::class, $builder->getDefinition('.autowire_inline.initial.2')->getClass());
        self::assertSame('.autowire_inline.later.1', (string) $later->getArgument(0));
    }

    public function testVariadicTailAndCustomParameterBagAccess()
    {
        $builder = new class extends ContainerBuilder {
            public int $reads = 0;

            public function getParameterBag(): ParameterBagInterface
            {
                ++$this->reads;

                return parent::getParameterBag();
            }
        };
        $service = $builder->register('example', InlineVariadic::class)->setAutowired(true);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertSame([], $service->getArguments());
        self::assertGreaterThan(0, $builder->reads);
    }

    public function testSuppliedAttributeNeedsANonBuiltinType()
    {
        $builder = new ContainerBuilder();
        $explicit = new AutowireInline(ArrayObject::class);
        $service = $builder->register('owner', InlineOuter::class)->setAutowired(true)
            ->setArguments([null])->addMethodCall('configure', [$explicit]);
        (new ResolveAutowireInlineAttributesPass())->process($builder);
        self::assertSame($explicit, $service->getMethodCalls()[0][1][0]);
        self::assertFalse($builder->hasDefinition('.autowire_inline.owner.1'));
    }

    public function testDerivedPassSeesOrdinaryRootsAndTheirArguments()
    {
        $pass = new class extends ResolveAutowireInlineAttributesPass {
            public array $seen = [];

            protected function processValue(mixed $value, bool $isRoot = false): mixed
            {
                if ($value instanceof Definition || $value instanceof Reference) {
                    $this->seen[] = $value;
                }

                return parent::processValue($value, $isRoot);
            }
        };
        $builder = new ContainerBuilder();
        $reference = new Reference('target');
        $plain = $builder->register('plain', stdClass::class)->setArguments([$reference]);
        $pass->process($builder);
        self::assertSame([$builder->getDefinition('service_container'), $plain, $reference], $pass->seen);
    }
}

final class InlineConsumer
{
    public function __construct(
        #[AutowireInline(stdClass::class)] stdClass $first,
        #[AutowireInline(ArrayObject::class)] ArrayObject $second,
        #[AutowireInline(ArrayObject::class)] ArrayObject $third,
    ) {
    }
}

final class InlineOuter
{
    public function __construct(#[AutowireInline(InlineInner::class)] InlineInner $inner)
    {
    }

    public function configure(#[AutowireInline(stdClass::class)] object $value): static
    {
        return $this;
    }
}

final class InlineInner
{
    public function __construct(#[AutowireInline(ArrayObject::class, arguments: ['%inline.value%'])] object $value)
    {
    }
}

final class InlineVariadic
{
    public function __construct(string $first, #[AutowireInline(stdClass::class)] object ...$rest)
    {
    }
}
