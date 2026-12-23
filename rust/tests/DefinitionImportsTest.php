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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class DefinitionImportsTest extends TestCase
{
    public function testImportPreservesOrderAndTheExistingSnapshot()
    {
        $target = new ContainerBuilder();
        $kept = $target->register('kept', 'Old');
        $before = $target->getDefinitions();
        $source = new ContainerBuilder();
        $source->register('kept', 'Ignore')->addTag('container.excluded');
        $number = $source->register('-2', 'Number');
        $source->register('gap', 'Gap');
        $text = $source->register('01', 'Text');
        $source->removeDefinition('gap');
        $target->merge($source);

        $this->assertSame(['service_container' => $source->getDefinition('service_container'), 'kept' => $kept, -2 => $number, '01' => $text], $target->getDefinitions());
        $this->assertNotSame($before['service_container'], $target->getDefinition('service_container'));
        $this->assertSame(['service_container', 'kept'], array_keys($before));
    }

    public function testReplacementClearsOnlyTheAffectedAliasesAndMarkers()
    {
        $target = new ContainerBuilder();
        $target->register('old', 'Original');
        $target->setAlias('alias', 'old');
        $target->setAlias('keep', 'old');
        foreach (['removed', 'other'] as $id) {
            $target->register($id, 'Gone');
            $target->removeDefinition($id);
        }
        $source = new ContainerBuilder();
        $source->register('keep', 'DoNotReplace')->addTag('container.excluded');
        foreach (['old', 'alias', 'removed'] as $id) {
            $source->register($id, 'New');
        }
        $target->merge($source);

        $this->assertSame(['keep'], array_keys($target->getAliases()));
        $this->assertSame(['other' => true], $target->getRemovedIds());
        foreach (['old', 'alias', 'removed'] as $id) {
            $this->assertSame($source->getDefinition($id), $target->getDefinition($id));
        }
    }

    public function testReplacingTheContainerCanChangeTheImport()
    {
        $source = new ContainerBuilder();
        $later = $source->register('later', 'New');
        $target = new ContainerBuilder();
        $old = $target->register('later', 'Old');
        $target->setDefinition('service_container', new class($later) extends Definition {
            public function __construct(private Definition $later)
            {
                parent::__construct();
            }

            public function __destruct()
            {
                $this->later->addTag('container.excluded');
            }
        });
        $target->merge($source);
        $this->assertSame($old, $target->getDefinition('later'));
    }

    public function testWeakMapCallbackSeesTheOriginalSetter()
    {
        $source = new ContainerBuilder();
        $source->register('first', 'New');
        $source->register('later', 'New');
        $target = new ContainerBuilder();
        $map = new WeakMap();
        $map[$target->register('first', 'Old')] = new class {
            public function __destruct()
            {
                throw new RuntimeException('stop import');
            }
        };

        try {
            $target->merge($source);
            $this->fail('The weak key was retained.');
        } catch (RuntimeException $e) {
            $this->assertSame('stop import', $e->getMessage());
            $this->assertContains('setDefinition', array_column($e->getTrace(), 'function'));
            $this->assertFalse($target->hasDefinition('later'));
        }
    }

    public function testLaterReferenceIsReadAfterTheCallback()
    {
        $source = new class extends ContainerBuilder {
            public Definition $later;

            public function getDefinitions(): array
            {
                $definitions = parent::getDefinitions();
                $definitions['later'] = &$this->later;

                return $definitions;
            }
        };
        $source->later = new Definition('Original');
        $source->setDefinition('first', new class($source) extends Definition {
            public function __construct(private ContainerBuilder $source)
            {
                parent::__construct();
            }

            public function hasTag(string $name): bool
            {
                $this->source->later = new Definition('Replacement');

                return false;
            }
        });

        $target = new ContainerBuilder();
        $target->merge($source);
        $this->assertSame('Replacement', $target->getDefinition('later')->getClass());
        $this->assertNull(ReflectionReference::fromArrayElement($target->getDefinitions(), 'later'));
    }

    public function testLastExcludedDefinitionLivesThroughAliasLoading()
    {
        $source = new class extends ContainerBuilder {
            private WeakReference $last;

            public function getDefinitions(): array
            {
                $last = (new Definition())->addTag('container.excluded');
                $this->last = WeakReference::create($last);

                return parent::getDefinitions() + ['last' => $last];
            }

            public function getAliases(): array
            {
                if (null === $this->last->get()) {
                    throw new LogicException('Last definition released too early.');
                }

                return parent::getAliases();
            }
        };
        $target = new ContainerBuilder();
        $old = $target->register('last', 'Kept');
        $target->merge($source);
        $this->assertSame($old, $target->getDefinition('last'));
    }

    public function testInvalidIdLeavesTheEarlierEntriesInPlace()
    {
        $source = new class extends ContainerBuilder {
            public function getDefinitions(): array
            {
                return parent::getDefinitions() + ["bad\nid" => new Definition(), 'last' => new Definition()];
            }
        };
        $source->register('early', 'Early');
        $target = new ContainerBuilder();

        try {
            $target->merge($source);
            $this->fail('Expected an invalid service ID.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("bad\nid", $e->getMessage());
            $this->assertSame($source->getDefinition('early'), $target->getDefinition('early'));
            $this->assertFalse($target->hasDefinition('last'));
        }
    }
}
