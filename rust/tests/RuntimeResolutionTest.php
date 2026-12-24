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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\EmptyParameterValueException;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class RuntimeResolutionTest extends TestCase
{
    public function testCachedReferencesAndLiteralBranchesPreserveKeysAndTheSource()
    {
        $builder = new ContainerBuilder();
        $builder->set('012', $first = new stdClass());
        $builder->set('-3', $second = new ArrayObject());
        $arguments = [
            'first' => $ref = new Reference('012'),
            -5 => [false, null, 3.5, '100%', "\0string"],
            '003' => new TypedReference('-3', ArrayObject::class),
            15 => new Reference('012', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE),
        ];
        next($arguments);

        $resolved = $builder->resolveServices($arguments);
        self::assertSame(['first' => $first, -5 => $arguments[-5], '003' => $second, 15 => $first], $resolved);
        self::assertSame(-5, key($resolved));
        self::assertSame($ref, $arguments['first']);
        $resolved[] = 'next';
        self::assertSame(16, array_key_last($resolved));
    }

    public function testNestedArrayCursorsAndAppendPositions()
    {
        $builder = new ContainerBuilder();
        $inner = ['a', 'b', 'c'];
        unset($inner[1]);
        end($inner);
        next($inner);
        $arguments = ['nested' => $inner, 15 => 'deleted'];
        unset($arguments[15]);
        next($arguments);

        $resolved = $builder->resolveServices($arguments);
        self::assertSame('nested', key($resolved));
        self::assertSame(0, key($resolved['nested']));
        self::assertNull(key($inner));
        self::assertNull(key($arguments));
        $resolved[] = 3;
        $resolved['nested'][] = 4;
        self::assertSame(16, array_key_last($resolved));
        self::assertSame(3, array_key_last($resolved['nested']));
    }

    public function testAServiceFactoryCanReplaceALaterSharedService()
    {
        $builder = new ContainerBuilder();
        $builder->set('shared', $first = new stdClass());
        $replacement = new stdClass();
        $builder->register('factory')->setFactory([RuntimeResolutionFactory::class, 'replace'])
            ->setArguments([new Reference('service_container'), $replacement]);
        $ref = new Reference('shared');

        $resolved = $builder->resolveServices([$ref, [1, 2], new Reference('factory'), true, $ref]);

        self::assertSame($first, $resolved[0]);
        self::assertSame($replacement, $resolved[2]);
        self::assertSame($replacement, $resolved[4]);
    }

    public function testNestedInlineDefinitionsUseOneServiceWithinEachResolution()
    {
        $builder = new ContainerBuilder();
        $definition = new Definition(stdClass::class);
        $args = [$definition, 'literal', ['same' => $definition], [1, 2, 3]];
        $first = $builder->resolveServices($args);
        $second = $builder->resolveServices($args);

        self::assertSame($first[0], $first[2]['same']);
        self::assertSame($second[0], $second[2]['same']);
        self::assertNotSame($first[0], $second[0]);
    }

    public function testMutableEntriesStayLiveAcrossCallbacks()
    {
        $builder = new ContainerBuilder();
        $builder->set('target', $target = new stdClass());
        $later = 1;
        $ref = new class('target', static function () use (&$later) {
            $later = new Reference('target');
        }) extends Reference {
            public function __construct(string $id, private Closure $onRead)
            {
                parent::__construct($id);
            }

            public function __toString(): string
            {
                ($this->onRead)();

                return parent::__toString();
            }
        };

        self::assertSame([$target, false, [$target]], $builder->resolveServices([$ref, false, [&$later]]));
        self::assertSame($target, $later);
    }

    public function testParametersAreReadFromTheCurrentBagWithoutResolvingTheirContents()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('nothing', null);
        $builder->setParameter('options', $options = ['raw' => '%later%', 'enabled' => false]);
        $args = ['name' => new Parameter('nothing'), new Parameter('options'), 13 => new Parameter('nothing')];
        self::assertSame(['name' => null, $options, 13 => null], $builder->resolveServices($args));
        $builder->setParameter('nothing', 0);
        self::assertSame(['name' => 0, $options, 13 => 0], $builder->resolveServices($args));
    }

    public function testParameterOverridesCanChangeLaterValues()
    {
        $bag = new class extends ParameterBag {
            public function get(string $name): string
            {
                $value = parent::get($name);
                $this->set($name, $value.'!');

                return $value;
            }
        };
        $builder = new ContainerBuilder($bag);
        $builder->setParameter('first', 'ready');
        $ref = new Parameter('first');
        self::assertSame(['ready', [], 'ready!'], $builder->resolveServices([$ref, [], $ref]));
    }

    public function testEmptyAndMissingParametersFailInOrder()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('required', '');
        $builder->getParameterBag()->cannotBeEmpty('required', 'Specify a value.');
        $arguments = ['prefix', new Parameter('required'), new Parameter('missing')];

        try {
            $builder->resolveServices($arguments);
            self::fail('An empty required parameter should fail.');
        } catch (EmptyParameterValueException $e) {
            self::assertSame('Specify a value.', $e->getMessage());
        }

        $builder->setParameter('required', 'ready');
        $this->expectException(ParameterNotFoundException::class);
        $builder->resolveServices($arguments);
    }

    public function testParametersAndLazyArgumentsRemainDeferred()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('text', 'hello');
        $builder->register('lazy', stdClass::class)->setPublic(true);
        $reference = new Reference('lazy');
        $resolved = $builder->resolveServices([
            1,
            new Parameter('text'),
            new ServiceClosureArgument($reference),
            new IteratorArgument([$reference]),
            new ServiceLocatorArgument(['key' => $reference]),
        ]);

        self::assertSame('hello', $resolved[1]);
        self::assertFalse($builder->initialized('lazy'));
        $service = $resolved[2]();
        self::assertSame([$service], iterator_to_array($resolved[3]));
        self::assertSame($service, $resolved[4]->get('key'));
    }

    public function testMissingServiceDoesNotRunLaterCallbacks()
    {
        $builder = new ContainerBuilder();
        $builder->register('last', stdClass::class)->setPublic(true);
        try {
            $builder->resolveServices([true, new Reference('missing'), 42, new Reference('last')]);
            self::fail('Missing reference should have thrown.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('missing', $e->getId());
        }

        self::assertFalse($builder->initialized('last'));
        $builder->set('missing', $service = new stdClass());
        self::assertSame([$service, null], $builder->resolveServices([new Reference('missing'), new Reference('absent', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
    }

    public function testReferencesKeepTheOriginalDestructionOrder()
    {
        $log = new ArrayObject();
        $builder = new ContainerBuilder();
        $builder->set('one', new stdClass());
        $builder->set('two', new stdClass());

        $builder->resolveServices([
            new LoggedRuntimeReference('one', $log),
            [1, 2],
            new LoggedRuntimeReference('two', $log),
            42,
        ]);

        self::assertSame(['one', 'two'], $log->getArrayCopy());
    }
}

final class LoggedRuntimeReference extends Reference
{
    public function __construct(string $id, private ArrayObject $log)
    {
        parent::__construct($id);
    }

    public function __destruct()
    {
        $this->log[] = (string) $this;
    }
}

final class RuntimeResolutionFactory
{
    public static function replace(ContainerBuilder $builder, object $service): object
    {
        $builder->set('shared', $service);

        return $service;
    }
}
