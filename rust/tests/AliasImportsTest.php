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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class AliasImportsTest extends TestCase
{
    public function testUnionPreservesOrderIdentityAndThePreviousSnapshot()
    {
        $builder = new ContainerBuilder();
        $existing = $builder->setAlias('kept', 'old');
        $snapshot = $builder->getAliases();
        $incoming = ['kept' => $existing, 'gap' => new Alias('unused'), -2 => new Alias('-02'), '01' => new Alias('1', true)];
        unset($incoming['gap']);
        $builder->addAliases($incoming);

        $this->assertSame(['kept' => $existing], $snapshot);
        $this->assertSame($incoming, $builder->getAliases());
        $this->assertSame($incoming['01'], $builder->getAlias('01'));
        $this->assertSame('-02', (string) $builder->getAlias('-2'));
    }

    public function testOrderedWritesReplaceDefinitionsAliasesAndRemovedIds()
    {
        $builder = new ContainerBuilder();
        $builder->register('service', stdClass::class);
        $builder->setAlias('old', 'original');
        foreach (['back', 'gone'] as $id) {
            $builder->setAlias($id, 'removed');
            $builder->removeAlias($id);
        }
        $new = new Alias('target', true);
        $builder->addAliases(['service' => $new, 'old' => 'changed', 'back' => 'target']);

        $this->assertSame(['old', 'service', 'back'], array_keys($builder->getAliases()));
        $this->assertSame($new, $builder->getAlias('service'));
        $this->assertFalse($builder->hasDefinition('service'));
        $this->assertFalse($builder->getAlias('back')->isPublic());
        $this->assertSame('changed', (string) $builder->getAlias('old'));
        $this->assertSame(['gone' => true], $builder->getRemovedIds());
    }

    public function testSelfReferenceLeavesTheEarlierAliasesAfterReset()
    {
        $builder = new ContainerBuilder();
        $builder->setAlias('obsolete', 'target');
        $kept = new Alias('other');
        try {
            $builder->setAliases(['first' => $kept, -9 => new Alias('-9'), 'late' => 'unused']);
            $this->fail('Expected the numeric self-reference to fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('An alias cannot reference itself, got a circular reference on "-9".', $e->getMessage());
            $this->assertSame(['first' => $kept], $builder->getAliases());
        }
    }

    public function testCustomCastCanRebindALaterReference()
    {
        $builder = new ContainerBuilder();
        $later = new Alias('old');
        $first = new class($later) extends Alias {
            public function __construct(private Alias &$later)
            {
                parent::__construct('first.target');
            }

            public function __toString(): string
            {
                $this->later = new Alias('changed');

                return parent::__toString();
            }
        };
        $builder->addAliases(['first' => $first, 'later' => &$later]);

        $this->assertSame('changed', (string) $builder->getAlias('later'));
        $this->assertSame($later, $builder->getAlias('later'));
        $this->assertNull(ReflectionReference::fromArrayElement($builder->getAliases(), 'later'));
    }

    public function testOverriddenSetterSeesEachInputBeforeCoercingItsTarget()
    {
        $builder = new class extends ContainerBuilder {
            public array $seen = [];

            public function setAlias(string $alias, string|Alias $id): Alias
            {
                $this->seen[] = [$alias, $id];

                return parent::setAlias($alias, $id);
            }
        };
        $other = new Alias('target');
        $builder->addAliases([0 => 'service', 'other' => $other]);
        $this->assertSame([['0', 'service'], ['other', $other]], $builder->seen);
    }

    public function testWeakKeyReleaseStopsImportInTheSetter()
    {
        $builder = new ContainerBuilder();
        $values = new WeakMap();
        $values[$builder->setAlias('first', 'before')] = new class {
            public function __destruct()
            {
                throw new RuntimeException('released');
            }
        };

        try {
            $builder->addAliases(['first' => new Alias('new'), 'later' => new Alias('target')]);
            $this->fail('Expected the weak key to be released.');
        } catch (RuntimeException $e) {
            $this->assertSame('released', $e->getMessage());
            $this->assertContains('setAlias', array_column($e->getTrace(), 'function'));
            $this->assertFalse($builder->hasAlias('later'));
        }
    }

    public function testInvalidIdDoesNotInitializeALaterGhost()
    {
        $builder = new ContainerBuilder();
        $reflection = new ReflectionClass(Alias::class);
        $ghost = $reflection->newLazyGhost(static function () {
            throw new LogicException('Unexpected initialization.');
        });
        $first = new Alias('target');
        try {
            $builder->addAliases(['first' => $first, "bad\nid" => 'target', 'later' => $ghost]);
            $this->fail('Expected the invalid alias ID to fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("bad\nid", $e->getMessage());
            $this->assertTrue($reflection->isUninitializedLazyObject($ghost));
            $this->assertSame(['first' => $first], $builder->getAliases());
        }
    }
}
