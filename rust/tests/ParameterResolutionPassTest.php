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
use Symfony\Component\DependencyInjection\Compiler\ResolveParameterPlaceHoldersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;

final class ParameterResolutionPassTest extends TestCase
{
    public function testScalarTypesAndBinaryKeysSurviveRepeatedResolution()
    {
        $pass = new ResolveParameterPlaceHoldersPass();
        $builder = new ContainerBuilder();
        $builder->setParameter('port', 42);
        $builder->setParameter('off', false);
        $builder->setParameter('empty', null);
        $builder->setParameter('rate', 1.5);
        $builder->setParameter("name\0\xFF", 'text');
        $definition = $builder->register('consumer');
        for ($i = 0; $i < 3; ++$i) {
            $definition->setArguments(['%port%', 'off' => '%off%', 7 => '%empty%', "k\0" => '%rate%', '007' => "%name\0\xFF%"]);
            $pass->process($builder);
            self::assertSame([42, 'off' => false, 7 => null, "k\0" => 1.5, '007' => 'text'], $definition->getArguments());
        }
    }

    public function testRebuildResetsAnOldAppendIndexAndTheCursor()
    {
        $values = ['first', 'second', 9 => 'deleted'];
        unset($values[9]);
        next($values);
        $builder = new ContainerBuilder();
        $definition = $builder->register('consumer')->setArguments($values);
        (new ResolveParameterPlaceHoldersPass())->process($builder);
        $resolved = $definition->getArguments();
        self::assertSame('first', current($resolved));
        $resolved[] = 'third';
        self::assertSame(['first', 'second', 'third'], $resolved);
    }

    public function testLaterKeysWinAndArraysKeepTheRequestedResolutionPolicy()
    {
        foreach ([true, false] as $arrays) {
            $builder = new ContainerBuilder();
            $builder->setParameter('key', 'same');
            $builder->setParameter('items', ['a', 'b']);
            $builder->setParameter('none', []);
            $builder->register('warm')->addArgument('%key%');
            $definition = $builder->register('reader')->setProperties(['same' => 42, '%key%' => '%items%', 'none' => '%none%']);
            (new ResolveParameterPlaceHoldersPass($arrays))->process($builder);

            self::assertSame(['same' => $arrays ? ['a', 'b'] : '%items%', 'none' => []], $definition->getProperties());
        }
    }

    public function testAGetterCanReplaceTheNextParameter()
    {
        $bag = new class extends ParameterBag {
            public array $seen = [];

            public function get(string $name): array|bool|string|int|float|UnitEnum|null
            {
                $this->seen[] = $name;
                if ('first' === $name) {
                    $this->set('second', 'changed');
                }

                return parent::get($name);
            }
        };
        $builder = new ContainerBuilder($bag);
        $builder->setParameter('first', 'one');
        $builder->setParameter('second', 'original');
        $definition = $builder->register('consumer')->setArguments(['%first%', '%second%']);
        (new ResolveParameterPlaceHoldersPass())->process($builder);

        self::assertSame(['one', 'changed'], $definition->getArguments());
        self::assertSame(['first', 'second'], $bag->seen);
    }

    public function testNestedCallsAndFactoriesResolveWithTheirOwningDefinition()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('method', 'create');
        $builder->setParameter('label', 'title');
        $builder->setParameter('source', 'source.php');
        $ref = new Reference('source');
        $child = new Definition(null, [$ref]);
        $child->setFile('%source%')->addMethodCall('%method%', ['%label%']);
        $definition = $builder->register('parent')->addArgument($child)->setFactory([$ref, '%method%']);
        $builder->register('42')->addArgument('literal');
        $builder->register('skip')->addTag('container.excluded')->addArgument('%missing%');
        $pass = new ResolveParameterPlaceHoldersPass();
        $pass->process($builder);

        self::assertSame('source.php', $child->getFile());
        self::assertSame([['create', ['title']]], $child->getMethodCalls());
        self::assertSame([$ref, 'create'], $definition->getFactory());
        self::assertSame($ref, $child->getArgument(0));
        self::assertSame('42', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testPlainRootWalkPreservesExclusionsAndAliasErrors()
    {
        $builder = new ContainerBuilder();
        $builder->register('gone');
        $builder->register('42', stdClass::class);
        $builder->removeDefinition('gone');
        $builder->register('excluded')->addTag('container.excluded')->addArgument('%unknown%');
        $pass = new ResolveParameterPlaceHoldersPass();
        $pass->process($builder);
        self::assertSame('42', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));

        $builder->setAlias('%missing%', '42');
        try {
            $pass->process($builder);
            self::fail('Expected a missing alias parameter.');
        } catch (ParameterNotFoundException $e) {
            self::assertStringContainsString('"%missing%"', $e->getMessage());
            self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
        }
    }

    public function testFailureAfterAValidValueNeverPublishesPartialResults()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('valid', 'resolved');
        $builder->register('warm')->addArgument('%valid%');
        $arguments = ['%valid%', '%missing%'];
        $reader = $builder->register('consumer')->setArguments($arguments);
        $pass = new ResolveParameterPlaceHoldersPass();
        try {
            $pass->process($builder);
            self::fail('Expected a missing argument.');
        } catch (ParameterNotFoundException $e) {
            self::assertStringContainsString('"consumer"', $e->getMessage());
            self::assertSame($arguments, $reader->getArguments());
        }

        $builder->setParameter('missing', 'found');
        $pass->process($builder);
        self::assertSame(['resolved', 'found'], $reader->getArguments());
    }
}
