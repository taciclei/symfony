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
use Symfony\Component\DependencyInjection\Compiler\Compiler;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class CompilerOrderTest extends TestCase
{
    public function testPrioritiesStayInsideTheirPhaseAndTiesKeepRegistrationOrder()
    {
        $config = new PassConfig();
        $this->clearPhases($config);
        $first = new OrderProbePass();
        $second = new OrderProbePass();
        $last = new OrderProbePass();
        $config->addPass($last, PassConfig::TYPE_BEFORE_OPTIMIZATION, \PHP_INT_MIN);
        $config->addPass($first, PassConfig::TYPE_BEFORE_OPTIMIZATION, \PHP_INT_MAX);
        $config->addPass($second, PassConfig::TYPE_BEFORE_OPTIMIZATION, \PHP_INT_MAX);
        $config->addPass($first, PassConfig::TYPE_BEFORE_OPTIMIZATION, \PHP_INT_MAX);
        $config->addPass($second, PassConfig::TYPE_OPTIMIZE, \PHP_INT_MAX);
        $config->addPass($last, PassConfig::TYPE_BEFORE_REMOVING, -1);
        $config->addPass($second, PassConfig::TYPE_REMOVE, 100);
        $config->addPass($first, PassConfig::TYPE_AFTER_REMOVING, 101);

        self::assertSame([$first, $second, $first, $last], $config->getBeforeOptimizationPasses());
        self::assertSame([$config->getMergePass(), $first, $second, $first, $last, $second, $last, $second, $first], $config->getPasses());
    }

    public function testChangingTheScheduleDoesNotChangeTheActiveIteration()
    {
        $compiler = new Compiler();
        $config = $compiler->getPassConfig();
        $this->clearPhases($config);
        $container = new ContainerBuilder();
        $events = [];
        $later = new OrderProbePass(static function () use (&$events) {
            $events[] = 'later';
        });
        $config->addPass(new OrderProbePass(static function (ContainerBuilder $builder) use ($config, &$events, $later) {
            $events[] = 'first';
            $builder->setParameter('seen', 'visible');
            $config->setRemovingPasses([$later]);
        }));
        $config->addPass(new OrderProbePass(static function (ContainerBuilder $builder) use (&$events) {
            $events[] = $builder->getParameter('seen');
        }), PassConfig::TYPE_REMOVE);

        $compiler->compile($container);
        self::assertSame(['first', 'visible'], $events);
        $compiler->compile($container);
        self::assertSame(['first', 'visible', 'first', 'later'], $events);
    }

    public function testExceptionsStopTheIterationAndClearTheGraph()
    {
        $compiler = new Compiler();
        $config = $compiler->getPassConfig();
        $this->clearPhases($config);
        $failure = new RuntimeException('failed pass');
        $graph = $compiler->getServiceReferenceGraph();
        $graph->connect('source', null, 'target');
        $config->addPass(new OrderProbePass(static function () use ($failure) {
            throw $failure;
        }), PassConfig::TYPE_REMOVE, 10);
        $config->addPass(new OrderProbePass(static function () {
            self::fail('A pass ran after an exception.');
        }), PassConfig::TYPE_REMOVE, 1);

        try {
            $compiler->compile(new ContainerBuilder());
            self::fail('The original exception must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame([], $graph->getNodes());
    }

    public function testNamedEntriesAndReferenceWritesUsePhpMergeRules()
    {
        $config = new PassConfig();
        $this->clearPhases($config);
        $a = new OrderProbePass();
        $b = new OrderProbePass();
        $linked = $a;
        $config->setOptimizationPasses(['shared' => $a, 17 => &$linked]);
        $config->setRemovingPasses(['shared' => $b, -2 => $a]);

        $passes = $config->getPasses();
        self::assertSame([$config->getMergePass(), 'shared' => $b, $a, $a], $passes);
        $passes[1] = $b;
        self::assertSame($b, $linked);
        self::assertSame(['shared' => $a, $b], $config->getOptimizationPasses());
    }

    public function testEachReadStartsWithAFreshCursorAndAppendPosition()
    {
        $config = new PassConfig();
        $this->clearPhases($config);
        $a = new OrderProbePass();
        $b = new OrderProbePass();
        $passes = [$a, $b, $a];
        next($passes);
        unset($passes[2]);
        $config->setOptimizationPasses($passes);

        $result = $config->getOptimizationPasses();
        self::assertSame(0, key($result));
        $result[] = $b;
        self::assertSame([$a, $b, $b], $result);
        self::assertSame([$a, $b], $config->getOptimizationPasses());
        self::assertSame(1, key($passes));
    }

    public function testOverriddenGettersAreCalledOnEveryRead()
    {
        $config = new class extends PassConfig {
            public int $visits = 0;

            public function getOptimizationPasses(): array
            {
                ++$this->visits;

                return [new OrderProbePass()];
            }
        };
        $this->clearPhases($config);

        self::assertNotSame($config->getPasses()[1], $config->getPasses()[1]);
        self::assertSame(2, $config->visits);
    }

    public function testManyPrioritiesAndReplacementOfTheMergePass()
    {
        $config = new PassConfig();
        $this->clearPhases($config);
        $passes = [];
        for ($i = 0; $i < 129; ++$i) {
            $config->addPass($passes[] = new OrderProbePass(), PassConfig::TYPE_AFTER_REMOVING, $i);
        }
        $before = $config->getPasses();
        $config->setMergePass($merge = new OrderProbePass());
        self::assertNotSame($merge, $before[0]);
        self::assertSame([$merge, ...array_reverse($passes)], $config->getPasses());
    }

    private function clearPhases(PassConfig $config): void
    {
        $config->setMergePass(new OrderProbePass());
        $config->setBeforeOptimizationPasses([]);
        $config->setOptimizationPasses([]);
        $config->setBeforeRemovingPasses([]);
        $config->setRemovingPasses([]);
        $config->setAfterRemovingPasses([]);
    }
}

final class OrderProbePass extends MergeExtensionConfigurationPass
{
    public function __construct(private ?Closure $callback = null)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        if (null !== $this->callback) {
            ($this->callback)($container);
        }
    }
}
