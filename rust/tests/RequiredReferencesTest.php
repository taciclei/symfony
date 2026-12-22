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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\AutowiringFailedReference;
use Symfony\Component\DependencyInjection\Compiler\CheckExceptionOnInvalidReferenceBehaviorPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class RequiredReferencesTest extends TestCase
{
    public function testReferencePoliciesAndNumericKeys()
    {
        $builder = new ContainerBuilder();
        $builder->register('-1');
        $builder->setAlias('002', '-1');
        $ref = new TypedReference('002', 'Example');
        $args = new IteratorArgument([new Reference('-1'), $ref, new Reference('later', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]);
        $root = $builder->register('0')->setArguments([$args])->addMethodCall('after', [new Reference('missing', 2)]);
        $builder->register('excluded')->addTag('container.excluded')->addArgument(new Reference('invalid'));

        $pass = new CheckExceptionOnInvalidReferenceBehaviorPass();
        $pass->process($builder);

        self::assertSame($args, $root->getArgument(0));
        self::assertSame($ref, $args->getValues()[1]);
        self::assertSame('0', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testRequiredTargetsUseTheLiveContainer()
    {
        $builder = new class extends ContainerBuilder {
            public array $visited = [];

            public function has(string $id): bool
            {
                $this->visited[] = $id;
                if ('create' === $id) {
                    $this->register('after');

                    return true;
                }

                return parent::has($id);
            }
        };
        $builder->register('before')->setArguments([new Reference('create', 0), new Reference('optional', 4), new Reference('after')]);
        $builder->visited = [];
        (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($builder);

        self::assertSame(['create', 'after'], $builder->visited);
        self::assertTrue($builder->hasDefinition('after'));
    }

    public function testAvailableServiceOutsideDefinitionsAndAliases()
    {
        $builder = new ContainerBuilder();
        $builder->set('only.in.parent', $service = new stdClass());
        $builder->register('consumer')->setFactory([new Reference('only.in.parent'), 'create']);
        (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($builder);

        self::assertFalse($builder->hasDefinition('only.in.parent'));
        self::assertSame($service, $builder->get('only.in.parent'));
    }

    public function testHiddenConsumerUsesFirstRequiredIncomingService()
    {
        $builder = new ContainerBuilder();
        $hidden = $builder->register('.inner')->setProperties(['target' => new Reference('absent', 0)]);
        $graph = $builder->getCompiler()->getServiceReferenceGraph();
        $graph->connect('unrelated', null, '.inner', $hidden, new Reference('.inner', 2));
        $graph->connect('origin', null, '.inner', $hidden, new Reference('.inner'));
        try {
            (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($builder);
            self::fail('Expected an unresolved runtime reference.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('origin', $e->getSourceId());
            self::assertSame('absent', $e->getId());
        }
    }

    public function testAlternativesPreserveOrderAndExcludeTheCurrentId()
    {
        $builder = new ContainerBuilder();
        foreach (['unrelated', 'module', '.modul', 'my.modul.component', 'model', 'mod'] as $id) {
            $builder->register($id);
        }
        $builder->setAlias('modulx', 'module');
        $builder->register('modula')->setArguments([new Definition(null, [new Reference('modul')])]);
        try {
            (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($builder);
            self::fail('Expected a missing service.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame(['module', 'my.modul.component', 'model', 'modulx'], $e->getAlternatives());
            self::assertSame('modula', $e->getSourceId());
        }
    }

    public function testLocatorContextIsReleasedAfterFailureAndThePassCanBeReused()
    {
        $builder = new ContainerBuilder();
        $pass = new CheckExceptionOnInvalidReferenceBehaviorPass();
        ServiceLocatorTagPass::register($builder, ['task' => new Reference('task')], 'runner');
        (new AnalyzeServiceReferencesPass())->process($builder);
        try {
            $pass->process($builder);
            self::fail('Expected a missing locator entry.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('runner', $e->getSourceId());
            self::assertSame('task', $e->getId());
        }

        self::assertSame([], (new ReflectionProperty($pass, 'serviceLocatorContextIds'))->getValue($pass));
        self::assertSame([], $builder->findTaggedServiceIds('container.service_locator_context'));
        $builder->register('task');
        $pass->process($builder);
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
    }

    public function testAutowiringMessageIsEvaluatedOnce()
    {
        $builder = new ContainerBuilder();
        $calls = 0;
        $ref = new AutowiringFailedReference(new TypedReference('absent', 'Example'), static function () use (&$calls) {
            ++$calls;

            return ' Look for Example.';
        });
        $builder->register('root')->setConfigurator([$ref, 'init']);
        try {
            (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($builder);
            self::fail('Expected a failed autowiring reference.');
        } catch (ServiceNotFoundException $e) {
            self::assertStringEndsWith(' Look for Example.', $e->getMessage());
            self::assertSame(1, $calls);
        }
    }
}
