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
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ExtensionCompilerPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

final class ExtensionPassesTest extends TestCase
{
    public function testEqualObjectsHaveIndependentPriorities()
    {
        $builder = new ContainerBuilder();
        $extension = new AutomaticPassExtension('store');
        $other = clone $extension;
        $builder->registerExtension($extension);
        $builder->addCompilerPass($other);

        (new ExtensionCompilerPass())->process($builder);

        self::assertSame(1, $extension->calls);
        self::assertSame(0, $other->calls);
    }

    public function testAllPhasesReserveTheSameInstance()
    {
        $builder = new ContainerBuilder();
        $config = $builder->getCompilerPassConfig();
        $config->getPasses();
        $extensions = [];
        foreach ([PassConfig::TYPE_BEFORE_OPTIMIZATION, PassConfig::TYPE_OPTIMIZE, PassConfig::TYPE_BEFORE_REMOVING, PassConfig::TYPE_REMOVE, PassConfig::TYPE_AFTER_REMOVING] as $i => $phase) {
            $extension = $extensions[] = new AutomaticPassExtension((string) $i);
            $builder->registerExtension($extension);
            $builder->addCompilerPass($extension, $phase, \PHP_INT_MAX);
            $builder->addCompilerPass($extension, $phase, \PHP_INT_MIN);
        }
        $builder->registerExtension($extensions[] = new PassivePassExtension('passive'));
        $builder->registerExtension($extensions[] = new AutomaticPassExtension('direct'));

        (new ExtensionCompilerPass())->process($builder);

        self::assertSame([0, 0, 0, 0, 0, 0, 1], array_column($extensions, 'calls'));
    }

    public function testRegistrationOrderIncludesRepeatedAliasesForTheSameObject()
    {
        $builder = new ContainerBuilder();
        $builder->registerExtension($extension = new AutomaticPassExtension('0'));
        $builder->registerExtension(new PassivePassExtension('1'));
        $extension->alias = '2';
        $builder->registerExtension($extension);

        $pass = new ExtensionCompilerPass();
        $pass->process($builder);
        self::assertSame(2, $extension->calls);
        $builder->addCompilerPass($extension);
        $pass->process($builder);
        self::assertSame(2, $extension->calls);
    }

    public function testChangesFromACallbackApplyToTheNextPass()
    {
        $builder = new ContainerBuilder();
        $second = new AutomaticPassExtension('second');
        $third = new AutomaticPassExtension('third');
        $builder->registerExtension(new AutomaticPassExtension('first', static function (ContainerBuilder $container) use ($second, $third) {
            $container->addCompilerPass($second);
            $container->registerExtension(new PassivePassExtension('second'));
            $container->registerExtension($third);
        }));
        $builder->registerExtension($second);

        $pass = new ExtensionCompilerPass();
        $pass->process($builder);
        self::assertSame([1, 0], [$second->calls, $third->calls]);
        $pass->process($builder);
        self::assertSame([1, 1], [$second->calls, $third->calls]);
    }

    public function testReentrantCallUsesANewSnapshot()
    {
        $builder = new ContainerBuilder();
        $pass = new ExtensionCompilerPass();
        $builder->registerExtension($first = new AutomaticPassExtension('first', static function (ContainerBuilder $container) use ($pass) {
            $container->addCompilerPass($container->getExtension('first'));
            $pass->process($container);
        }));
        $builder->registerExtension($second = new AutomaticPassExtension('second'));

        $pass->process($builder);

        self::assertSame([1, 2], [$first->calls, $second->calls]);
    }

    public function testRemovedPassSurvivesUntilTheLastCallback()
    {
        $builder = new ContainerBuilder();
        $builder->addCompilerPass($temporary = new AutomaticPassExtension('scheduled'));
        $watch = WeakReference::create($temporary);
        unset($temporary);
        $builder->registerExtension(new AutomaticPassExtension('remove', static function (ContainerBuilder $container) {
            $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        }));
        $builder->registerExtension(new AutomaticPassExtension('observe', static function () use ($watch) {
            self::assertInstanceOf(AutomaticPassExtension::class, $watch->get());
        }));

        (new ExtensionCompilerPass())->process($builder);

        self::assertNull($watch->get());
    }

    public function testReferencesCanChangeLaterExtensionsAndPasses()
    {
        $builder = new ContainerBuilder();
        $from = new PassivePassExtension('later');
        $to = new AutomaticPassExtension('later');
        $scheduled = new AutomaticPassExtension('scheduled');
        $slot = $scheduled;
        $first = new AutomaticPassExtension('first', static function () use (&$from, &$slot, $to) {
            $from = $to;
            $slot = $to;
        });
        $builder->getCompilerPassConfig()->setBeforeOptimizationPasses([&$slot]);
        (new ReflectionProperty(ContainerBuilder::class, 'extensions'))->setValue($builder, ['first' => $first, 'later' => &$from, 'scheduled' => $scheduled]);

        (new ExtensionCompilerPass())->process($builder);

        self::assertSame([1, 0, 1], [$first->calls, $to->calls, $scheduled->calls]);
    }

    public function testCustomGettersRunOnceAndInOrder()
    {
        $builder = new class extends ContainerBuilder {
            public array $log = [];

            public function getCompilerPassConfig(): PassConfig
            {
                $this->log[] = 'config';

                return parent::getCompilerPassConfig();
            }

            public function getExtensions(): array
            {
                $this->log[] = 'extensions';

                return parent::getExtensions();
            }
        };
        $builder->registerExtension(new AutomaticPassExtension('first', static function (ContainerBuilder $container) {
            $container->log[] = 'run';
        }));

        (new ExtensionCompilerPass())->process($builder);

        self::assertSame(['config', 'extensions', 'run'], $builder->log);
    }

    public function testFailureStopsThePassAndAllowsReuse()
    {
        $builder = new ContainerBuilder();
        $failure = new LogicException('extension failure');
        $builder->registerExtension($bad = new AutomaticPassExtension('bad', static fn () => throw $failure));
        $builder->registerExtension($later = new AutomaticPassExtension('later'));
        $pass = new ExtensionCompilerPass();

        try {
            $pass->process($builder);
            self::fail('The first extension should throw.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame(0, $later->calls);
        $builder->addCompilerPass($bad);
        $pass->process($builder);
        self::assertSame([1, 1], [$bad->calls, $later->calls]);
    }
}

class PassivePassExtension extends Extension
{
    public int $calls = 0;

    public function __construct(
        public string $alias,
        private ?Closure $callback = null,
    ) {
    }

    public function getAlias(): string
    {
        return $this->alias;
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function process(ContainerBuilder $container): void
    {
        ++$this->calls;
        if ($this->callback) {
            ($this->callback)($container);
        }
    }
}

final class AutomaticPassExtension extends PassivePassExtension implements CompilerPassInterface
{
}
