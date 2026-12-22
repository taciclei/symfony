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
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\DefinitionErrorExceptionPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as ServiceException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class DefinitionErrorsTest extends TestCase
{
    public function testFinalNestedErrorKeepsThePositionOfItsOwner()
    {
        $container = new ContainerBuilder();
        $container->register('first')->addError('outer')
            ->addArgument((new Definition())->addError('argument'))
            ->setProperty('property', (new Definition())->addError('property'))
            ->addMethodCall('set', [(new Definition())->addError('method')])
            ->setFactory([(new Definition())->addError('factory'), 'make'])
            ->setConfigurator([(new Definition())->addError('configurator')->addError('extra'), 'configure']);
        $container->register('next')->addError('next');

        self::assertSame('configurator', $this->error($container));
    }

    public function testDeferredEdgesCannotHideAnotherStrictReference()
    {
        foreach ([[0, 1, 4], [1, 0, 4], [4, 0, 3], [0, 2, 0]] as $modes) {
            $container = new ContainerBuilder();
            $container->register('broken')->addError('strict');
            $container->register('optional')->addArgument(new Reference('broken', 0));
            $consumer = $container->register('consumer');
            foreach ($modes as $mode) {
                $consumer->addArgument(new Reference('broken', $mode));
            }
            self::assertSame('strict', $this->error($container));
        }
    }

    public function testNumericIdsAndWrappersCanDeferAChain()
    {
        $container = new ContainerBuilder();
        $container->register('0')->addError('leaf');
        $container->register('01')->addArgument(new ServiceClosureArgument(new TypedReference('0', stdClass::class)));
        $container->register('-1')->addArgument(new IteratorArgument([new Reference('01')]));
        $consumer = $container->register('root')->addArgument(new ServiceLocatorArgument(['service' => new Reference('-1', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE)]));

        self::assertNull($this->error($container));
        $consumer->setProperty('strict', new Reference('-1'));
        self::assertSame('leaf', $this->error($container));
    }

    public function testCyclesShareVisitedSourcesAndSelfReferencesAreIgnored()
    {
        $container = new ContainerBuilder();
        $container->register('a')->addError('a')->addArgument(new Reference('b'));
        $container->register('b')->addError('b')->addArgument(new Reference('a'));
        self::assertNull($this->error($container));
        $container->register('outside')->addArgument(new Reference('a'));
        self::assertSame('a', $this->error($container));

        $other = new ContainerBuilder();
        $other->register('self')->addError('standalone')->addArgument(new Reference('self', ContainerInterface::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE));
        self::assertSame('standalone', $this->error($other));
    }

    public function testExcludedRootsAndTaggedErrorsDoNotDropNestedChecks()
    {
        $container = new ContainerBuilder();
        $container->register('excluded')->addTag('container.excluded')->addError('excluded')->addArgument(new Reference('wrapped'));
        $container->register('wrapped')->addTag('container.error')->addError('tagged')
            ->addArgument((new Definition())->addError('inner'));
        $container->register('optional')->addArgument(new Reference('wrapped', 0));

        self::assertNull($this->error($container));
        $container->getDefinition('excluded')->clearTag('container.excluded')->addTag('container.error');
        self::assertSame('inner', $this->error($container));
    }

    public function testOnlyTheSelectedDefinitionEvaluatesLazyMessages()
    {
        $events = [];
        $container = new ContainerBuilder();
        foreach (['deferred', 'bad', 'later'] as $name) {
            $container->register($name)->addError(static function () use (&$events, $name): string {
                $events[] = $name;

                return $name;
            });
        }
        $container->register('root')->addArgument(new Reference('deferred', 0));

        self::assertSame('bad', $this->error($container));
        self::assertSame(['bad'], $events);
    }

    public function testCustomWrapperReadsOnceWithoutCallingItsSetter()
    {
        $container = new ContainerBuilder();
        $later = new Definition();
        $custom = new class($later) implements ArgumentInterface {
            public int $reads = 0;

            public function __construct(private Definition $later)
            {
            }

            public function getValues(): array
            {
                ++$this->reads;
                $this->later->addError('created during traversal');

                return [new Reference('later')];
            }

            public function setValues(array $values): void
            {
                throw new LogicException('Unexpected setter.');
            }
        };
        $container->register('first')->addArgument($custom);
        $container->setDefinition('later', $later);
        self::assertSame('created during traversal', $this->error($container));
        self::assertSame(1, $custom->reads);
    }

    public function testFailureReleasesStateAndKeepsTheLastNonExcludedId()
    {
        $pass = new DefinitionErrorExceptionPass();
        $container = new ContainerBuilder();
        $container->register('broken')->addError('first');
        $container->register('42')->setConfigurator([new Reference('broken'), 'configure']);
        $container->register('ignored')->addTag('container.excluded');

        self::assertSame('first', $this->error($container, $pass));
        foreach (['sourceReferences', 'erroredDefinitions'] as $name) {
            self::assertSame([], (new ReflectionProperty($pass, $name))->getValue($pass));
        }
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        self::assertSame('42', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
        self::assertNull($this->error(new ContainerBuilder(), $pass));
    }

    public function testSubclassCanInspectEveryDefinition()
    {
        $pass = new class extends DefinitionErrorExceptionPass {
            public array $seen = [];

            protected function processValue(mixed $value, bool $isRoot = false): mixed
            {
                if ($value instanceof Definition) {
                    $this->seen[] = $this->currentId;
                }

                return parent::processValue($value, $isRoot);
            }
        };
        $container = new ContainerBuilder();
        $container->register('outer')->addArgument(new Definition());
        $pass->process($container);
        self::assertSame(['service_container', 'outer', 'outer'], $pass->seen);
    }

    private function error(ContainerBuilder $container, ?DefinitionErrorExceptionPass $pass = null): ?string
    {
        try {
            ($pass ?? new DefinitionErrorExceptionPass())->process($container);
        } catch (ServiceException $e) {
            return $e->getMessage();
        }

        return null;
    }
}
