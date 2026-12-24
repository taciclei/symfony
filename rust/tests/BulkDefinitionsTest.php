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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\BadMethodCallException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class BulkDefinitionsTest extends TestCase
{
    public function testResetPreservesSparseIdsAndObjectIdentity()
    {
        $builder = new ContainerBuilder();
        $builder->register('old', stdClass::class);
        $snapshot = $builder->getDefinitions();
        $lazy = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
            throw new LogicException('Unexpected definition initialization.');
        });
        $items = ['first' => new Definition(), 'gap' => new Definition(), -1 => $lazy, '01' => new ChildDefinition('first')];
        unset($items['gap']);
        $builder->setDefinitions($items);
        $builder->addDefinitions($items);

        $this->assertSame(['service_container', 'old'], array_keys($snapshot));
        $this->assertSame($items, $builder->getDefinitions());
        $this->assertSame($lazy, $builder->getDefinition('-1'));
        $this->assertTrue((new ReflectionClass(Definition::class))->isUninitializedLazyObject($lazy));
    }

    public function testExcludedServicesReplaceDefinitionsAndAliases()
    {
        $builder = new ContainerBuilder();
        $builder->register('existing', 'Previous');
        $builder->setAlias('redirect', 'existing');
        foreach (['back', 'gone'] as $id) {
            $builder->register($id, stdClass::class);
            $builder->removeDefinition($id);
        }

        $excluded = (new Definition('Current'))->addTag('container.excluded');
        $replacement = new Definition();
        $builder->addDefinitions(['redirect' => $excluded, 'existing' => $excluded, 'service_container' => $replacement, 'back' => $replacement]);

        $this->assertSame(['service_container' => $replacement, 'existing' => $excluded, 'redirect' => $excluded, 'back' => $replacement], $builder->getDefinitions());
        $this->assertSame(['gone' => true], $builder->getRemovedIds());
        $this->assertFalse($builder->hasAlias('redirect'));
    }

    public function testLateInvalidIdLeavesEarlierWritesAfterReset()
    {
        $builder = new ContainerBuilder();
        $first = new Definition();
        try {
            $builder->setDefinitions(['first' => $first, "bad\nid" => new Definition(), 'late' => new Definition()]);
            $this->fail('Expected the setter to reject the invalid ID.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame("Invalid service id: \"bad\nid\".", $e->getMessage());
            $this->assertSame(['first' => $first], $builder->getDefinitions());
        }
    }

    public function testCompiledContainerAcceptsEmptyBatchesAndRejectsTheFirstWrite()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $builder->addDefinitions([]);

        try {
            $builder->setDefinitions(['' => new Definition()]);
            $this->fail('Expected the compiled container to refuse additions.');
        } catch (BadMethodCallException $e) {
            $this->assertSame('Adding definition to a compiled container is not allowed.', $e->getMessage());
            $this->assertSame([], $builder->getDefinitions());
        }
    }

    public function testSetterCanRebindALaterEntry()
    {
        $builder = new class extends ContainerBuilder {
            public array $calls = [];
            public Definition $later;

            public function setDefinition(string $id, Definition $definition): Definition
            {
                if ('0' === $id) {
                    $this->later = new Definition('Changed');
                }
                $this->calls[] = $id;

                return parent::setDefinition($id, $definition);
            }
        };
        $builder->calls = [];
        $builder->later = new Definition('Previous');
        $builder->addDefinitions([0 => new Definition(), 'last' => &$builder->later]);

        $this->assertSame(['0', 'last'], $builder->calls);
        $this->assertSame('Changed', $builder->getDefinition('last')->getClass());
        $this->assertNull(ReflectionReference::fromArrayElement($builder->getDefinitions(), 'last'));
    }

    public function testWeakKeyDestructionStopsReplacementInSetter()
    {
        $builder = new ContainerBuilder();
        $map = new WeakMap();
        $map[$builder->register('first', 'Old')] = new class {
            public function __destruct()
            {
                throw new RuntimeException('released');
            }
        };

        try {
            $builder->addDefinitions(['first' => new Definition('New'), 'last' => new Definition()]);
            $this->fail('Expected the old definition to be released.');
        } catch (RuntimeException $e) {
            $this->assertSame('released', $e->getMessage());
            $this->assertContains('setDefinition', array_column($e->getTrace(), 'function'));
            $this->assertFalse($builder->hasDefinition('last'));
        }
    }

    public function testNestedDestructorCanReplaceALaterDefinition()
    {
        $builder = new ContainerBuilder();
        $later = new Definition('Old');
        $builder->register('first')->addArgument(new class($later) {
            public function __construct(private Definition &$later)
            {
            }

            public function __destruct()
            {
                $this->later = new Definition('Changed');
            }
        });

        $builder->addDefinitions(['first' => new Definition(), 'last' => &$later]);
        $this->assertSame('Changed', $builder->getDefinition('last')->getClass());
        $this->assertSame($later, $builder->getDefinition('last'));
    }
}
