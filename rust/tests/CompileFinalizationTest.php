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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class CompileFinalizationTest extends TestCase
{
    public function testSparseDefinitionsAndAliasesPreserveKeysAndPreviousRemovals()
    {
        $builder = $this->builder();
        $builder->register('0');
        $builder->register('old');
        $builder->register('01');
        $builder->register('.internal');
        $builder->register('-1');
        $builder->removeDefinition('old');
        $builder->setAlias('3', 'target');
        $builder->setAlias('gone', 'target');
        $builder->setAlias('end', 'target');
        $builder->removeAlias('gone');
        $builder->setAlias('public', 'target')->setPublic(true);
        $builder->setAlias('.hidden', new class('target') extends Alias {
            public function isPrivate(): bool
            {
                throw new LogicException('Hidden aliases have no visibility callback.');
            }
        });
        $before = $builder->getRemovedIds();
        $builder->compile();

        self::assertSame(['old' => true, 'gone' => true], $before);
        self::assertSame($before + [0 => true, '01' => true, -1 => true, 3 => true, 'end' => true], $builder->getRemovedIds());
    }

    public function testAliasSeesEarlierFlagsAndCanChangeLaterVisibility()
    {
        $builder = $this->builder();
        $builder->register('first');
        $builder->setAlias('before', 'target');
        $hook = new class($builder) extends Alias {
            public array $seen = [];

            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct('target');
            }

            public function isPrivate(): bool
            {
                $this->seen[] = [$this->builder->isCompiled(), $this->builder->getRemovedIds()];
                $this->builder->getAlias('after')->setPublic(true);

                return true;
            }
        };
        $builder->setAlias('hook', $hook);
        $builder->setAlias('after', 'target');
        $builder->compile();

        self::assertSame([[true, ['first' => true, 'before' => true]]], $hook->seen);
        self::assertSame(['first' => true, 'before' => true, 'hook' => true], $builder->getRemovedIds());
    }

    public function testThrowingDefinitionLeavesEarlierUpdatesAndTheOriginalException()
    {
        $builder = $this->builder();
        $builder->register('before');
        $failure = new RuntimeException('stop');
        $builder->setDefinition('throw', new class($failure) extends Definition {
            public function __construct(private Throwable $failure)
            {
                parent::__construct();
            }

            public function isPrivate(): bool
            {
                throw $this->failure;
            }
        });
        $builder->register('after');
        try {
            $builder->compile();
            self::fail('Expected the visibility callback to throw.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertTrue($builder->isCompiled());
        self::assertSame(['before' => true], $builder->getRemovedIds());
    }

    public function testParameterResolutionCanReleaseTheLastDefinitionBeforeVisibilityIsRead()
    {
        foreach ([false, true] as $tracking) {
            $bag = new class extends ParameterBag {
                public ContainerBuilder $builder;

                public function resolve(): void
                {
                    $this->builder->removeDefinition('tail');
                    parent::resolve();
                }
            };
            $builder = $bag->builder = $this->builder($bag);
            $builder->setResourceTracking($tracking);
            $builder->register('first');
            $events = new ArrayObject();
            $builder->setDefinition('tail', new class($builder, $events) extends Definition {
                public function __construct(private ContainerBuilder $builder, private ArrayObject $events)
                {
                    parent::__construct();
                }

                public function __destruct()
                {
                    $this->events[] = [$this->builder->isCompiled(), $this->builder->getRemovedIds()];
                    $this->builder->getDefinition('first')->setPublic(true);
                }
            });
            $builder->compile();
            self::assertSame([[true, ['tail' => true]]], $events->getArrayCopy());
            self::assertSame(['tail' => true], $builder->getRemovedIds());
        }
    }

    public function testReferencedFlagsAndArrayBindingsArePreserved()
    {
        $builder = $this->builder();
        $builder->register('first');
        $builder->register('last');
        $flag = false;
        $ids = ['last' => &$flag];
        Closure::bind(static function () use ($builder, &$ids) {
            $builder->removedIds = &$ids;
        }, null, ContainerBuilder::class)();
        $builder->compile();

        self::assertTrue($flag);
        self::assertSame(['last' => true, 'first' => true], $ids);
        $flag = false;
        self::assertFalse($builder->getRemovedIds()['last']);
    }

    private function builder(?ParameterBag $bag = null): ContainerBuilder
    {
        $builder = new ContainerBuilder($bag);
        $builder->setResourceTracking(false);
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
        $builder->register('target', stdClass::class)->setPublic(true);

        return $builder;
    }
}
