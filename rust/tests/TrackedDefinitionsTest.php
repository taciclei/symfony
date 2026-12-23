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
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class TrackedDefinitionsTest extends TestCase
{
    public function testReflectionCanChangeLaterLazyFlags()
    {
        $builder = $this->builder();
        $builder->register('early', 'First')->setLazy(true);
        $builder->register('0', 'Zero');
        $builder->register('remove', 'Removed');
        $builder->register('01', 'LeadingZero')->setLazy(true);
        $builder->removeDefinition('remove');
        $builder->register('.hidden', 'Hidden');
        $builder->onReflection = static function (string $class) use ($builder) {
            if ('First' === $class) {
                $builder->getDefinition('0')->setLazy(true);
                $builder->getDefinition('01')->setLazy(false);
            } elseif ('Zero' === $class) {
                $builder->getDefinition('.hidden')->setLazy(true);
            }
        };
        $builder->compile();

        self::assertSame(['First', 'Zero', 'Hidden'], $builder->visits);
        self::assertTrue($builder->isCompiled());
    }

    public function testReplacementsAndAppendsDoNotChangeTheSnapshot()
    {
        $builder = $this->builder();
        $builder->register('early', 'First')->setLazy(true);
        $builder->register('later', 'Original')->setLazy(true);
        $builder->onReflection = static function (string $class) use ($builder) {
            if ('First' === $class) {
                $builder->register('later', 'Replaced')->setLazy(true);
                $builder->register('extra', 'Inserted')->setLazy(true);
            }
        };
        $builder->compile();

        self::assertSame(['First', 'Original'], $builder->visits);
        self::assertSame('Replaced', $builder->getDefinition('later')->getClass());
        self::assertTrue($builder->hasDefinition('extra'));
    }

    public function testTrackingCanStopInsideIsLazy()
    {
        $builder = $this->builder();
        $builder->setDefinition('custom', new class($builder) extends Definition {
            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct('Custom');
            }

            public function isLazy(): bool
            {
                $this->builder->setResourceTracking(false);

                return true;
            }
        });
        $builder->register('later', 'NotVisited')->setLazy(true);
        $builder->compile();

        self::assertSame(['Custom'], $builder->visits);
        self::assertFalse($builder->isTrackingResources());
    }

    public function testThrowingCallbackDoesNotInitializeTheNextDefinition()
    {
        $builder = $this->builder();
        $builder->register('early', 'First')->setLazy(true);
        $class = new ReflectionClass(Definition::class);
        $ghost = $class->newLazyGhost(static function () {
            throw new LogicException('Unexpected initialization.');
        });
        $builder->setDefinition('later', $ghost);
        $failure = new RuntimeException('Stop tracking.');
        $builder->onReflection = static fn () => throw $failure;
        try {
            $builder->compile();
            self::fail('Expected the original exception.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertTrue($class->isUninitializedLazyObject($ghost));
        self::assertFalse($builder->isCompiled());
        self::assertSame(['First'], $builder->visits);
    }

    public function testAReferencedDefinitionCanBeReleasedOnTheNextAssignment()
    {
        $builder = $this->builder();
        $ref = new class($builder) extends Definition {
            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct('First');
                $this->setLazy(true);
            }

            public function __destruct()
            {
                $this->builder->getDefinition('second')->setLazy(true);
            }
        };
        Closure::bind(static function () use ($builder, &$ref) {
            $builder->definitions['first'] = &$ref;
        }, null, ContainerBuilder::class)();
        $builder->register('second', 'Second');
        $builder->register('tail', 'Tail');
        $builder->onReflection = static function (string $class) use (&$ref) {
            if ('First' === $class) {
                $ref = new Definition('Replacement');
            }
        };
        $builder->compile();

        self::assertSame(['First', 'Second'], $builder->visits);
        self::assertSame('Replacement', $builder->getDefinition('first')->getClass());
    }

    public function testTrackingIsReadAfterCompilerPasses()
    {
        $builder = $this->builder();
        $builder->setResourceTracking(false);
        $builder->register('early', 'First')->setLazy(true);
        $builder->getCompilerPassConfig()->setMergePass(new class extends MergeExtensionConfigurationPass {
            public function process(ContainerBuilder $container): void
            {
                $container->setResourceTracking(true);
            }
        });
        $builder->compile();

        self::assertSame(['First'], $builder->visits);
    }

    private function builder(): ContainerBuilder
    {
        $builder = new class extends ContainerBuilder {
            public array $visits = [];
            public ?Closure $onReflection = null;

            public function getReflectionClass(?string $class, bool $throw = true): ?ReflectionClass
            {
                $this->visits[] = $class;
                if ($this->onReflection) {
                    ($this->onReflection)($class);
                }

                return null;
            }
        };
        $passes = $builder->getCompilerPassConfig();
        $passes->setMergePass(new class extends MergeExtensionConfigurationPass {
            public function process(ContainerBuilder $container): void
            {
            }
        });
        $passes->setBeforeOptimizationPasses([]);
        $passes->setOptimizationPasses([]);
        $passes->setBeforeRemovingPasses([]);
        $passes->setRemovingPasses([]);
        $passes->setAfterRemovingPasses([]);

        return $builder;
    }
}
