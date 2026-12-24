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
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class BuilderFinalStateTest extends TestCase
{
    public function testDeletedIntegerStillDeterminesTheNextFreeIndex()
    {
        $builder = $this->builder();
        $builder->register('-7');
        $builder->register('01');
        $builder->register('a.b');
        $builder->setAlias('2', 'target');
        $builder->setAlias('public', 'target')->setPublic(true);
        $ids = [41 => true];
        unset($ids[41]);
        $this->setFlags($builder, $ids);
        $builder->compile();

        $actual = $builder->getRemovedIds();
        $actual[] = false;
        self::assertSame([-7 => true, '01' => true, 'a.b' => true, 2 => true, 42 => false], $actual);
        self::assertSame([], $ids);
    }

    public function testFirstPositiveIdAfterDeletionPreservesTheAppendIndex()
    {
        $builder = $this->builder();
        $builder->register('9');
        for ($i = 0; $i < 32; ++$i) {
            $builder->register('n.'.$i);
        }
        $ids = [128 => true];
        unset($ids[128]);
        $this->setFlags($builder, $ids);
        $builder->compile();

        $actual = $builder->getRemovedIds();
        $actual[] = false;
        self::assertSame(129, array_key_last($actual));
    }

    public function testExistingFalseFlagsKeepTheirPositionsAcrossGrowth()
    {
        $builder = $this->builder();
        $ids = ['end' => false, 0 => true, 's.18' => false];
        $expected = $ids;
        for ($i = 0; $i < 257; ++$i) {
            $builder->register('s.'.$i)->setPublic(1 === $i % 2);
            if (0 === $i % 2) {
                $expected['s.'.$i] = true;
            }
        }
        $builder->setAlias('end', 'target');
        $expected['end'] = true;
        $this->setFlags($builder, $ids);
        $builder->compile();

        self::assertSame($expected, $builder->getRemovedIds());
        self::assertSame(['end' => false, 0 => true, 's.18' => false], $ids);
    }

    public function testReplacingAnExistingFlagRunsItsDestructorAtTheCorrectPosition()
    {
        $builder = $this->builder();
        $builder->register('first');
        $builder->register('middle');
        $builder->setAlias('last', 'target');
        $seen = new ArrayObject();
        $this->setFlags($builder, ['middle' => new class($builder, $seen) {
            public function __construct(private ContainerBuilder $builder, private ArrayObject $seen)
            {
            }

            public function __destruct()
            {
                $this->seen[] = $this->builder->getRemovedIds();
                $this->builder->getAlias('last')->setPublic(true);
            }
        }]);
        $builder->compile();

        self::assertSame([['middle' => true, 'first' => true]], $seen->getArrayCopy());
        self::assertSame($seen[0], $builder->getRemovedIds());
    }

    public function testParameterResolutionCanUnsetTheFlagTable()
    {
        foreach ([true, false] as $public) {
            $bag = new class extends ParameterBag {
                public ContainerBuilder $builder;

                public function resolve(): void
                {
                    $reset = Closure::bind(static function (ContainerBuilder $builder) {
                        unset($builder->removedIds);
                    }, null, ContainerBuilder::class);
                    $reset($this->builder);
                    parent::resolve();
                }
            };
            $builder = $bag->builder = $this->builder($bag);
            $builder->register('service')->setPublic($public);
            $builder->compile();

            if ($public) {
                self::assertFalse((new ReflectionProperty(ContainerBuilder::class, 'removedIds'))->isInitialized($builder));
            } else {
                self::assertSame(['service' => true], $builder->getRemovedIds());
            }
        }
    }

    private function setFlags(ContainerBuilder $builder, array $flags): void
    {
        Closure::bind(static function () use ($builder, $flags) {
            $builder->removedIds = $flags;
        }, null, ContainerBuilder::class)();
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
