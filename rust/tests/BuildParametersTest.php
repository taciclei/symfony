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
use Symfony\Component\DependencyInjection\Compiler\RemoveBuildParametersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class BuildParametersTest extends TestCase
{
    public function testBinaryNamesAndNullValuesKeepTheirOrder()
    {
        $bag = new ParameterBag(['' => '', '.' => null, 'foo.bar' => true, ".x\0y" => false, "\xff." => 4, "..\xff" => [1]]);
        $bag->deprecate('.', 'test', '1.0');
        $bag->cannotBeEmpty(".x\0y", 'test');
        $builder = new ContainerBuilder($bag);
        $pass = new RemoveBuildParametersPass();
        $pass->process($builder);

        self::assertSame(['.' => null, ".x\0y" => false, "..\xff" => [1]], $pass->getRemovedParameters());
        self::assertSame(['' => '', 'foo.bar' => true, "\xff." => 4], $bag->all());
        self::assertSame([], $bag->allDeprecated());
        self::assertSame([], $bag->allNonEmpty());
        self::assertSame([
            RemoveBuildParametersPass::class.': Removing build parameter ".".',
            RemoveBuildParametersPass::class.": Removing build parameter \".x\0y\".",
            RemoveBuildParametersPass::class.": Removing build parameter \"..\xff\".",
        ], $builder->getCompiler()->getLog());
    }

    public function testTwoPassesKeepThenRemoveArrays()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('.container.dumper.inline_factories', true);
        $builder->setParameter('.empty', []);
        $builder->setParameter('runtime', '%value%');
        $builder->setParameter('.items', ['%value%']);
        $builder->setParameter('value', 'shop');
        $first = new RemoveBuildParametersPass(true);
        $first->process($builder);
        $before = $first->getRemovedParameters();
        $first->process($builder);
        self::assertSame(['.container.dumper.inline_factories' => true], $before);
        self::assertSame([], $first->getRemovedParameters());
        $last = new RemoveBuildParametersPass();
        $last->process($builder);
        self::assertSame(['.empty' => [], '.items' => ['%value%']], $last->getRemovedParameters());
        self::assertSame(['runtime' => '%value%', 'value' => 'shop'], $builder->getParameterBag()->all());
    }

    public function testRemovalSeesThePartialResultAndChangesALaterReference()
    {
        $pass = new RemoveBuildParametersPass(true);
        $bag = new class extends ParameterBag {
            public RemoveBuildParametersPass $pass;
            public array $seen = [];

            public function connect(mixed &$later): void
            {
                $this->parameters['.later'] = &$later;
            }

            public function remove(string $name): void
            {
                $this->seen[] = $this->pass->getRemovedParameters();
                $this->parameters['.later'] = ['kept'];
                $this->parameters['.new'] = 1;
                parent::remove($name);
            }
        };
        $bag->pass = $pass;
        $bag->set('.first', 1);
        $later = 2;
        $bag->connect($later);
        $pass->process(new ContainerBuilder($bag));

        self::assertSame([['.first' => 1]], $bag->seen);
        self::assertSame(['kept'], $later);
        self::assertSame(['.later' => ['kept'], '.new' => 1], $bag->all());
    }

    public function testLogCanChangeArrayPolicyMidPass()
    {
        $builder = new class extends ContainerBuilder {
            public array $seen = [];

            public function log(CompilerPassInterface $pass, string $message): void
            {
                $this->seen[] = [$pass->getRemovedParameters(), $this->getParameterBag()->all(), $message];
                $pass->__construct(true);
            }
        };
        $builder->setParameter('.first', 1);
        $builder->setParameter('.second', [2]);
        $pass = new RemoveBuildParametersPass();
        $pass->process($builder);

        self::assertSame([
            [['.first' => 1], ['.second' => [2]], 'Removing build parameter ".first".'],
            [['.first' => 1], ['.second' => [2]], 'Keeping array build parameter ".second" for placeholder resolution.'],
        ], $builder->seen);
    }

    public function testFailedRemovalLeavesOnlyAttemptedKeys()
    {
        $builder = new ContainerBuilder(new FrozenParameterBag(['public' => 0, '.first' => 1, '.second' => 2]));
        $pass = new RemoveBuildParametersPass();
        try {
            $pass->process($builder);
            self::fail('A frozen bag must reject removal.');
        } catch (LogicException $e) {
            self::assertSame(['.first' => 1], $pass->getRemovedParameters());
        }

        self::assertSame([], $builder->getCompiler()->getLog());
        self::assertSame(1, $builder->getParameter('.first'));
    }

    public function testSparseSnapshotAndLogExceptions()
    {
        $failure = new RuntimeException('log');
        $builder = new class extends ContainerBuilder {
            public RuntimeException $failure;

            public function log(CompilerPassInterface $pass, string $message): void
            {
                throw $this->failure;
            }
        };
        $builder->failure = $failure;
        $builder->setParameter('runtime', 1);
        $builder->setParameter('gap', 2);
        $builder->setParameter('.first', 3);
        $builder->setParameter('.second', 4);
        $builder->getParameterBag()->remove('gap');
        $pass = new RemoveBuildParametersPass();

        try {
            $pass->process($builder);
            self::fail('Logging must abort the pass.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(['.first' => 3], $pass->getRemovedParameters());
        self::assertSame(['runtime' => 1, '.second' => 4], $builder->getParameterBag()->all());
    }

    public function testCompiledContainerUsesPreservedPlaceholdersAndKeepsDumperOptions()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('shop', 'books');
        $builder->setParameter('.labels', ['%shop%']);
        $builder->setParameter('names', '%.labels%');
        $builder->setParameter('.container.dumper.inline_class_loader', false);
        $builder->compile();
        self::assertSame(['books'], $builder->getParameter('names'));
        self::assertFalse($builder->hasParameter('.container.dumper.inline_class_loader'));
        $removed = [];
        foreach ($builder->getCompilerPassConfig()->getPasses() as $pass) {
            if ($pass instanceof RemoveBuildParametersPass) {
                $removed += $pass->getRemovedParameters();
            }
        }
        self::assertFalse($removed['.container.dumper.inline_class_loader']);
    }

    public function testTemporaryArraysReleaseInSourceOrder()
    {
        $bag = new class extends ParameterBag {
            public array $released = [];

            public function all(): array
            {
                $result = [];
                foreach (['.build', 'visible', 'last'] as $name) {
                    $result[$name] = [new class($this->released, $name) {
                        public function __construct(private array &$released, private string $name)
                        {
                        }

                        public function __destruct()
                        {
                            $this->released[] = $this->name;
                        }
                    }];
                }

                return $result;
            }
        };
        (new RemoveBuildParametersPass(true))->process(new ContainerBuilder($bag));
        self::assertSame(['.build', 'visible', 'last'], $bag->released);
    }

    public function testLoggingUsesCustomPlaceholderResolutionForEveryMessage()
    {
        $builder = new class extends ContainerBuilder {
            public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
            {
                return 'custom '.$value;
            }
        };
        $pass = new RemoveBuildParametersPass();
        $builder->log($pass, 'tiny');
        $builder->log($pass, str_repeat('abc', 16));
        self::assertSame([
            $pass::class.': custom tiny',
            $pass::class.': custom '.str_repeat('abc', 16),
        ], $builder->getCompiler()->getLog());
    }

    public function testLoggingResolvesEnvironmentPlaceholdersAndPrefixesEachLine()
    {
        $builder = new ContainerBuilder();
        $marker = $builder->getParameter('env(SHOP_LABEL)');
        $pass = new RemoveBuildParametersPass();
        $builder->log($pass, str_repeat('x', 38));
        $builder->log($pass, "label\n".$marker);
        $builder->log($pass, 'EnV_'.str_repeat('a', 44));

        self::assertSame([
            $pass::class.': '.str_repeat('x', 38),
            $pass::class.": label\n".$pass::class.': %env(SHOP_LABEL)%',
            $pass::class.': EnV_'.str_repeat('a', 44),
        ], $builder->getCompiler()->getLog());
    }
}
