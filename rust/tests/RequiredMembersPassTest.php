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
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredMethodsPass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredPropertiesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Contracts\Service\Attribute\Required;

interface RequiredMemberContract
{
    #[Required]
    public function inherited(): void;
}

trait RequiredMemberTrait
{
    #[Required]
    public function fromTrait(): void
    {
    }
}

class RequiredMemberParent
{
    #[Required]
    private stdClass $privateParent;

    #[Required]
    public stdClass $publicParent;
}

class RequiredMemberFixture extends RequiredMemberParent implements RequiredMemberContract
{
    use RequiredMemberTrait {
        fromTrait as second;
    }

    #[Required]
    #[Target('required.clock')]
    public stdClass $clock;

    #[Required]
    public stdClass|DateTime $union;

    #[Required]
    public $untyped;

    #[Required]
    public function __construct()
    {
    }

    public function inherited(): void
    {
    }

    #[Required]
    public function setter(): void
    {
    }

    #[Required]
    public function withClock(): static
    {
        return clone $this;
    }
}

final class RequiredMembersPassTest extends TestCase
{
    public function testInheritedMethodsAndAliasesAreAppliedOnceAfterExplicitCalls()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register('reader', RequiredMemberFixture::class)->setAutowired(true);
        $definition->addMethodCall('sEtTEr', [42]);
        $pass = new AutowireRequiredMethodsPass();
        $pass->process($builder);
        $calls = $definition->getMethodCalls();
        self::assertSame([['withClock', [], true], ['sEtTEr', [42]], ['inherited', []], ['second', []], ['fromTrait', []]], $calls);
        $pass->process($builder);
        self::assertSame($calls, $definition->getMethodCalls());
    }

    public function testPropertiesRespectDeclaredTypesAndConfiguredNulls()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register('reader', RequiredMemberFixture::class)->setAutowired(true)->setProperty('publicParent', null);
        $pass = new AutowireRequiredPropertiesPass();
        $pass->process($builder);
        $properties = $definition->getProperties();
        self::assertSame(['publicParent', 'clock'], array_keys($properties));
        self::assertNull($properties['publicParent']);
        self::assertInstanceOf(TypedReference::class, $properties['clock']);
        self::assertSame('required.clock', $properties['clock']->getAttributes()[0]->name);
        $pass->process($builder);
        self::assertSame($properties, $definition->getProperties());
    }

    public function testNonAutowiredRootStillVisitsItsChildren()
    {
        $builder = new ContainerBuilder();
        $builder->register('first');
        $inner = (new Definition(RequiredMemberFixture::class))->setAutowired(true);
        $outer = $builder->register('outer', RequiredMemberFixture::class)->setArguments([[$inner]]);
        $builder->register('gone');
        $builder->register('42', RequiredMemberFixture::class)->setAutowired(true)->setAbstract(true);
        $excluded = $builder->register('excluded', RequiredMemberFixture::class)->setAutowired(true)->addTag('container.excluded');
        $builder->removeDefinition('gone');
        foreach ([new AutowireRequiredMethodsPass(), new AutowireRequiredPropertiesPass()] as $pass) {
            $pass->process($builder);
            self::assertSame('42', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
        }

        self::assertSame('withClock', $inner->getMethodCalls()[0][0]);
        self::assertSame(['clock', 'publicParent'], array_keys($inner->getProperties()));
        self::assertSame([], $outer->getProperties());
        self::assertSame([], $excluded->getMethodCalls());
    }

    public function testPropertyFailureDoesNotKeepThePreviousContainer()
    {
        $bad = new class {
            #[Required]
            private stdClass $hidden;
        };
        $builder = new ContainerBuilder();
        $definition = $builder->register('reader', $bad::class)->setAutowired(true);
        $pass = new AutowireRequiredPropertiesPass();
        try {
            $pass->process($builder);
            self::fail('Expected an inaccessible property.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('::$hidden', $e->getMessage());
            self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        }

        $definition->setClass(RequiredMemberFixture::class);
        $pass->process($builder);
        self::assertArrayHasKey('clock', $definition->getProperties());
    }

    public function testCustomGetterCanChangeALaterDefinition()
    {
        $builder = new ContainerBuilder();
        $builder->register('early', RequiredMemberFixture::class)->setAutowired(true);
        $later = new Definition(RequiredMemberFixture::class);
        $builder->setDefinition('custom', new class($later) extends Definition {
            public function __construct(private Definition $later)
            {
                parent::__construct();
            }

            public function isAutowired(): bool
            {
                $this->later->setAutowired(true);

                return false;
            }
        });
        $builder->setDefinition('later', $later);

        (new AutowireRequiredMethodsPass())->process($builder);
        self::assertSame('withClock', $later->getMethodCalls()[0][0]);
        $later->setAutowired(false);
        (new AutowireRequiredPropertiesPass())->process($builder);
        self::assertArrayHasKey('clock', $later->getProperties());
    }

    public function testOverriddenPassSeesPlainServices()
    {
        $builder = new ContainerBuilder();
        $builder->register('sample');
        $pass = new class extends AutowireRequiredMethodsPass {
            public array $seen = [];

            protected function processValue(mixed $value, bool $isRoot = false): mixed
            {
                if ($value instanceof Definition) {
                    $this->seen[] = $this->currentId;
                }

                return parent::processValue($value, $isRoot);
            }
        };
        $pass->process($builder);
        self::assertSame(['service_container', 'sample'], $pass->seen);
    }

    public function testWarningHandlerRunsAtTheOriginalVisit()
    {
        $builder = new ContainerBuilder();
        $builder->register('source')->setArguments([[\NAN]]);
        $later = $builder->register('later', RequiredMemberFixture::class);
        $count = 0;
        set_error_handler(static function (int $severity) use (&$count, $later): bool {
            if (\E_WARNING !== $severity) {
                return false;
            }

            ++$count;
            $later->setAutowired(true);

            return true;
        });

        try {
            (new AutowireRequiredMethodsPass())->process($builder);
            (new AutowireRequiredPropertiesPass())->process($builder);
        } finally {
            restore_error_handler();
        }

        self::assertSame(2, $count);
        self::assertSame('withClock', $later->getMethodCalls()[0][0]);
        self::assertArrayHasKey('clock', $later->getProperties());
    }
}
