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
use Symfony\Component\DependencyInjection\Compiler\CheckReferenceValidityPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class ReferenceValidityTest extends TestCase
{
    public function testLiveChangesAndFirstInvalidTarget()
    {
        $container = new ContainerBuilder();
        $first = $container->register('first', stdClass::class);
        $second = $container->register('second', stdClass::class);
        $container->register('source', stdClass::class)->setArguments([new Reference('missing'), ['nested' => [new TypedReference('first', 'T'), new Reference('second')]]]);
        $pass = new CheckReferenceValidityPass();
        $pass->process($container);
        $first->setAbstract(true);
        $second->setAbstract(true);
        foreach (['first', 'second'] as $id) {
            try {
                $pass->process($container);
                $this->fail('Expected an abstract target.');
            } catch (RuntimeException $e) {
                $this->assertSame(sprintf('The definition "source" has a reference to an abstract definition "%s". Abstract definitions cannot be the target of references.', $id), $e->getMessage());
                $this->assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
            }
            $container->getDefinition($id)->setAbstract(false);
        }
        $pass->process($container);
    }

    public function testAliasLookupAndNumericIds()
    {
        $container = new ContainerBuilder();
        $container->register('23', stdClass::class)->setAbstract(true);
        $container->setAlias('shortcut', '23');
        $source = $container->register('client', stdClass::class)->setArguments([new Reference('shortcut'), new Reference('023')]);
        $pass = new CheckReferenceValidityPass();
        $pass->process($container);

        $source->setProperty('id', new Reference('23'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('an abstract definition "23"');
        $pass->process($container);
    }

    public function testOnlyRootDefinitionsAreSkipped()
    {
        $container = new ContainerBuilder();
        $container->register('prototype', stdClass::class)->setAbstract(true);
        $nested = (new Definition(stdClass::class))->setAbstract(true)->setSynthetic(true)->addArgument(new Reference('prototype'));
        $container->setDefinition('ignored', $nested);
        $container->register('excluded', stdClass::class)->addTag('container.excluded')->addArgument(new Reference('prototype'));
        $pass = new CheckReferenceValidityPass();
        $pass->process($container);
        $container->register('outer', stdClass::class)->addArgument($nested);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The definition "outer" has a reference to an abstract definition "prototype"');
        $pass->process($container);
    }

    public function testReferenceConversionCanChangeTheNextTarget()
    {
        $container = new ContainerBuilder();
        $container->register('start', stdClass::class);
        $end = $container->register('end', stdClass::class);
        $first = new class($end) extends Reference {
            public int $calls = 0;

            public function __construct(private Definition $end)
            {
                parent::__construct('start');
            }

            public function __toString(): string
            {
                ++$this->calls;
                $this->end->setAbstract(true);

                return parent::__toString();
            }
        };
        $container->register('client', stdClass::class)->setArguments([$first, new Reference('end')]);
        try {
            (new CheckReferenceValidityPass())->process($container);
            $this->fail('Expected an abstract target after conversion.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('an abstract definition "end"', $e->getMessage());
        }
        $this->assertSame(2, $first->calls);
    }

    public function testMutableReferenceInsideIterator()
    {
        $container = new ContainerBuilder();
        $container->register('abstract', stdClass::class)->setAbstract(true);
        $ref = new Reference('missing');
        $iterator = new IteratorArgument([3 => [&$ref]]);
        $container->register('client', stdClass::class)->addArgument($iterator);
        $pass = new CheckReferenceValidityPass();
        $pass->process($container);
        $ref = new Reference('abstract');
        $this->assertSame($ref, $iterator->getValues()[3][0]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('an abstract definition "abstract"');
        $pass->process($container);
    }

    public function testSubclassSeesReferencesInOriginalOrder()
    {
        $container = new ContainerBuilder();
        $container->register('client', stdClass::class)
            ->setArguments([[new Reference('first')]])
            ->setProperty('field', new Reference('second'))
            ->addMethodCall('configure', [new Reference('third')])
            ->setFactory([new Reference('fourth'), 'build'])
            ->setConfigurator([new Reference('last'), 'run']);
        $pass = new class extends CheckReferenceValidityPass {
            public array $ids = [];

            protected function processValue(mixed $value, bool $isRoot = false): mixed
            {
                if ($value instanceof Reference) {
                    $this->ids[] = (string) $value;
                }

                return parent::processValue($value, $isRoot);
            }
        };
        $pass->process($container);
        $this->assertSame(['first', 'second', 'third', 'fourth', 'last'], $pass->ids);
    }
}
