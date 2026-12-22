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
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class MissingDependenciesTest extends TestCase
{
    private const TAG = 'container.remove_if_missing';

    public function testInvalidLaterTagPreventsAnyRemovalAndPassCanBeReused()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->addTag(self::TAG, ['service' => 'absent']);
        $builder->setAlias('link', 'first');
        $last = $builder->register('last')->addTag(self::TAG, ['class' => self::class, 'bad' => null]);
        $pass = new RemoveMissingDependenciesPass();
        try {
            $pass->process($builder);
            self::fail('All conditions must be validated before removal.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('service "last": unknown attribute "bad"', $e->getMessage());
        }

        self::assertSame([], $builder->getRemovedIds());
        self::assertSame([], $builder->getCompiler()->getLog());
        $last->clearTag(self::TAG);
        $pass->process($builder);
        self::assertSame(['first', 'link'], array_keys($builder->getRemovedIds()));
    }

    public function testReverseRemovalAndAliasesKeepDistinctLogAndRemovalOrder()
    {
        $builder = new ContainerBuilder();
        $builder->register('before')->addTag(self::TAG, ['service' => 'leaf']);
        $builder->register('parent')->addTag(self::TAG, ['service' => 'absent']);
        $builder->register('after')->addTag(self::TAG, ['service' => 'parent']);
        $builder->setAlias('left', 'parent');
        $builder->setAlias('right', 'parent');
        $builder->setAlias('leaf', 'left');

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertSame(['parent', 'leaf', 'left', 'right', 'after', 'before'], array_keys($builder->getRemovedIds()));
        self::assertSame(['parent', 'left', 'leaf', 'right', 'after', 'before'], array_map(static fn ($line) => explode('"', $line)[1], $builder->getCompiler()->getLog()));
    }

    public function testAliasCycleAndSparseAlternatives()
    {
        $builder = new ContainerBuilder();
        $builder->register('42');
        $builder->setAlias('loop', 'loop2');
        $builder->setAlias('loop2', 'loop');
        $builder->setAlias('available', '42');
        $builder->register('0')->addTag(self::TAG, ['service' => [3 => 'loop', 'key' => 'available']]);
        $builder->register('01')->addTag(self::TAG, ['service' => ['loop2', 'missing']]);
        $builder->register('-3')->addTag(self::TAG, ['service' => []]);

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertTrue($builder->hasDefinition('0'));
        self::assertSame(['01', -3], array_keys($builder->getRemovedIds()));
        self::assertSame(['loop', 'loop2', 'available'], array_keys($builder->getAliases()));
    }

    public function testServiceReferenceCanChangeDuringDestruction()
    {
        $builder = new ContainerBuilder();
        $choice = 'missing';
        $builder->register('source');
        $builder->setDefinition('expired', new class($choice) extends Definition {
            public function __construct(private string &$choice)
            {
                parent::__construct();
                $this->addTag('container.remove_if_missing', ['service' => 'missing']);
            }

            public function __destruct()
            {
                $this->choice = 'source';
            }
        });
        $builder->register('conditional')->addTag(self::TAG, ['service' => [&$choice]]);

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertSame('source', $choice);
        self::assertTrue($builder->hasDefinition('conditional'));
    }

    public function testAutoloadCanChangeLaterServicesBeforeTheNextSweep()
    {
        $builder = new ContainerBuilder();
        $builder->register('before')->addTag(self::TAG, ['service' => 'source']);
        $builder->register('source');
        $builder->register('dynamic')->addTag(self::TAG, ['class' => 'ConditionalLoader\Unavailable']);
        $builder->register('after')->addTag(self::TAG, ['service' => 'installed']);
        $loader = static function (string $class) use ($builder) {
            if ('ConditionalLoader\Unavailable' === $class) {
                $builder->removeDefinition('source');
                $builder->register('installed');
            }
        };

        spl_autoload_register($loader);
        try {
            (new RemoveMissingDependenciesPass())->process($builder);
        } finally {
            spl_autoload_unregister($loader);
        }

        self::assertSame(['source', 'dynamic', 'before'], array_keys($builder->getRemovedIds()));
        self::assertTrue($builder->hasDefinition('after'));
    }

    public function testCustomAliasConversionRunsInEachRequiredSweep()
    {
        $builder = new ContainerBuilder();
        $builder->register('source');
        $alias = new class('source') extends Alias {
            public int $reads = 0;

            public function __toString(): string
            {
                ++$this->reads;

                return parent::__toString();
            }
        };
        $builder->setAlias('custom', $alias);
        $alias->reads = 0;
        $builder->register('consumer')->addTag(self::TAG, ['service' => 'custom']);
        $builder->register('removed')->addTag(self::TAG, ['service' => 'absent']);

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertSame(3, $alias->reads);
        self::assertTrue($builder->hasDefinition('consumer'));
    }

    public function testFirstUnmetConditionDeterminesTheMessage()
    {
        $builder = new ContainerBuilder();
        $builder->register('source');
        $builder->register('removed')
            ->addTag(self::TAG, ['service' => 'source', 'class' => null])
            ->addTag(self::TAG, ['service' => ['one', 'two']])
            ->addTag(self::TAG, ['service' => 'three']);

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertSame([RemoveMissingDependenciesPass::class.': Removed service "removed"; reason: none of the services "one", "two" is there.'], $builder->getCompiler()->getLog());
    }

    public function testCustomBuilderStillControlsExistence()
    {
        $builder = new class extends ContainerBuilder {
            public int $reads = 0;

            public function hasDefinition(string $id): bool
            {
                if ('external' === $id) {
                    ++$this->reads;

                    return true;
                }

                return parent::hasDefinition($id);
            }
        };
        $builder->register('consumer')->addTag(self::TAG, ['service' => 'external']);

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertTrue($builder->hasDefinition('consumer'));
        self::assertSame(1, $builder->reads);
    }

    public function testLastAliasOutlivesRemovalOfItsParent()
    {
        $builder = new class extends ContainerBuilder {
            public ?bool $parentGone = null;
            private int $snapshots = 0;

            public function getAliases(): array
            {
                if (2 === ++$this->snapshots) {
                    // Only the inner snapshot owns the new target.
                    $this->setAlias('last', new class($this) extends Alias {
                        public function __construct(private ContainerBuilder $builder)
                        {
                            parent::__construct('parent');
                        }

                        public function __destruct()
                        {
                            $this->builder->parentGone = !$this->builder->hasAlias('parent');
                        }
                    });
                }

                return parent::getAliases();
            }
        };
        $builder->register('root')->addTag(self::TAG, ['service' => 'missing']);
        $builder->setAlias('parent', 'root');
        $builder->setAlias('first', 'parent');

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertTrue($builder->parentGone);
        self::assertSame([], $builder->getAliases());
    }

    public function testBuilderCanSupplyAnIterableTagList()
    {
        $builder = new class extends ContainerBuilder {
            public function findTaggedServiceIds(string $name, bool $throwOnAbstract = false): array
            {
                return ['item' => new ArrayIterator([['service' => 'missing']])];
            }
        };
        $builder->register('item');

        (new RemoveMissingDependenciesPass())->process($builder);

        self::assertFalse($builder->hasDefinition('item'));
    }
}
