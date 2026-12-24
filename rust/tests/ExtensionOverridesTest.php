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
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

final class ExtensionOverridesTest extends TestCase
{
    public function testOnlyReplacedServicesContributeEnvironmentCounts()
    {
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        $builder->register('first');
        $builder->setAlias('second', 'first');
        $builder->setDefinition('same', new CountingOverrideDefinition('same', $log));
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log) {
            foreach (['first', 'second', 'new'] as $name) {
                $definition = new CountingOverrideDefinition($name, $log);
                $definition->setArguments([$container->getParameter('env('.strtoupper($name).')')]);
                $container->setDefinition($name, $definition);
            }
        }));

        (new MergeExtensionConfigurationPass())->process($builder);

        self::assertSame(['first', 'second'], $log->getArrayCopy());
        self::assertSame(['FIRST' => 1, 'SECOND' => 1, 'NEW' => 0], $builder->getEnvCounters());
    }

    public function testRemovedEntriesAreStillVisitedInSnapshotOrder()
    {
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        $a = $builder->register('a');
        $b = $builder->register('b');
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log) {
            $container->setDefinition('a', new CountingOverrideDefinition('a', $log, static function () use ($container) {
                $container->removeDefinition('b');
                $container->register('added');
            }));
            $container->setDefinition('b', new CountingOverrideDefinition('b', $log));
            $container->register('tail');
        }));

        (new MergeExtensionConfigurationPass())->process($builder);

        self::assertSame(['a', 'b'], $log->getArrayCopy());
        self::assertSame($a, $builder->getDefinition('a'));
        self::assertSame($b, $builder->getDefinition('b'));
        self::assertTrue($builder->hasDefinition('added'));
    }

    public function testRepeatedObjectAndIntegerKeys()
    {
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        foreach (['-1', '7', 'hole', '007', 'last'] as $id) {
            $builder->register($id);
        }
        $builder->removeDefinition('hole');
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log) {
            $shared = new CountingOverrideDefinition('shared', $log);
            $container->setDefinition('-1', $shared);
            $container->setDefinition('007', new CountingOverrideDefinition('zeroes', $log));
            $container->setDefinition('7', $shared);
        }));

        (new MergeExtensionConfigurationPass())->process($builder);

        self::assertSame(['shared', 'shared', 'zeroes'], $log->getArrayCopy());
    }

    public function testChangingAReferenceAltersLaterEligibility()
    {
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        $builder->register('first');
        $original = $builder->register('second');
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log, $original) {
            $second = new CountingOverrideDefinition('second', $log);
            $first = new CountingOverrideDefinition('first', $log, static function () use (&$second, $original) {
                $second = $original;
            });
            (new ReflectionProperty(ContainerBuilder::class, 'definitions'))->setValue($container, ['first' => $first, 'second' => &$second]);
        }));

        (new MergeExtensionConfigurationPass())->process($builder);

        self::assertSame(['first'], $log->getArrayCopy());
        self::assertSame($original, $builder->getDefinition('second'));
    }

    public function testSkippedEntriesSurviveSerializationAndTheLastSurvivesRestoration()
    {
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        $builder->register('first');
        $builder->register('check');
        $builder->register('restored');
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log) {
            $container->setDefinition('first', new CountingOverrideDefinition('first', $log, static function () use ($container) {
                $container->removeDefinition('middle');
                $container->removeDefinition('tail');
            }));
            $container->setDefinition('restored', new ReleasedOverrideDefinition('restored', $log));
            $container->setDefinition('middle', new ReleasedOverrideDefinition('middle', $log));
            $container->removeDefinition('check');
            $container->setDefinition('check', new CountingOverrideDefinition('check', $log));
            $container->setDefinition('tail', new ReleasedOverrideDefinition('tail', $log));
        }));

        (new MergeExtensionConfigurationPass())->process($builder);

        self::assertSame(['first', 'check', 'released middle', 'released restored', 'released tail'], $log->getArrayCopy());
    }

    public function testEnvironmentExceptionReleasesTheSnapshotBeforeSavedDefinitions()
    {
        $builder = new ContainerBuilder(new class extends EnvPlaceholderParameterBag {
            public function getEnvPlaceholders(): array
            {
                throw new RuntimeException('Environment lookup failed.');
            }
        });
        $log = new ArrayObject();
        $builder->setDefinition('one', new ReleasedOverrideDefinition('old one', $log));
        $builder->setDefinition('middle', new ReleasedOverrideDefinition('old middle', $log));
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log) {
            $first = new CountingOverrideDefinition('first', $log, static fn () => $container->setDefinitions([]));
            $first->setArguments(['env_'.str_repeat('a', 64)]);
            $container->setDefinition('one', $first);
            $container->setDefinition('a', new ReleasedOverrideDefinition('a', $log));
            $container->setDefinition('middle', new ReleasedOverrideDefinition('middle', $log));
            $container->setDefinition('b', new ReleasedOverrideDefinition('b', $log));
            $container->setDefinition('tail', new ReleasedOverrideDefinition('tail', $log));
        }));

        try {
            (new MergeExtensionConfigurationPass())->process($builder);
            self::fail('Expected the environment lookup to fail.');
        } catch (RuntimeException $e) {
            self::assertSame('Environment lookup failed.', $e->getMessage());
        }

        self::assertSame(['first', 'released middle', 'released a', 'released b', 'released tail', 'released old one', 'released old middle'], $log->getArrayCopy());
    }

    public function testInPlaceChangesAreNotReplacements()
    {
        $builder = new ContainerBuilder();
        $log = new ArrayObject();
        $builder->setDefinition('original', new CountingOverrideDefinition('original', $log));
        $builder->register('other');
        $builder->registerExtension(new OverrideProbeExtension(static function (ContainerBuilder $container) use ($log) {
            $container->getDefinition('original')->setPublic(true);
            $container->setDefinition('other', new CountingOverrideDefinition('other', $log));
        }));

        (new MergeExtensionConfigurationPass())->process($builder);

        self::assertSame(['other'], $log->getArrayCopy());
        self::assertTrue($builder->getDefinition('original')->isPublic());
    }
}

final class OverrideProbeExtension implements ExtensionInterface, PrependExtensionInterface
{
    public function __construct(private Closure $prepare)
    {
    }

    public function getAlias(): string
    {
        return 'probe';
    }

    public function prepend(ContainerBuilder $container): void
    {
        ($this->prepare)($container);
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
    }
}

final class CountingOverrideDefinition extends Definition
{
    public function __construct(private string $label, private ArrayObject $log, private ?Closure $before = null)
    {
        parent::__construct();
    }

    public function __serialize(): array
    {
        $this->log[] = $this->label;
        if ($this->before) {
            ($this->before)();
        }

        return $this->getArguments();
    }
}

final class ReleasedOverrideDefinition extends Definition
{
    public function __construct(private string $label, private ArrayObject $log)
    {
        parent::__construct();
    }

    public function __destruct()
    {
        $this->log[] = 'released '.$this->label;
    }
}
