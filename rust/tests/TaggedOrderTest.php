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
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class TaggedOrderTest extends TestCase
{
    use PriorityTaggedServiceTrait;

    public function testTiesFollowRegistrationEvenAtBothIntegerLimits()
    {
        $builder = new ContainerBuilder();
        foreach (['last' => \PHP_INT_MIN, 'early' => \PHP_INT_MAX, 'middle' => 0, 'equal' => \PHP_INT_MAX, 'end' => \PHP_INT_MIN] as $id => $priority) {
            $builder->register($id)->addTag('role', ['priority' => $priority]);
        }
        $refs = $this->findAndSortTaggedServices('role', $builder);
        self::assertSame(['early', 'equal', 'middle', 'last', 'end'], array_map('strval', $refs));
        self::assertSame(Reference::class, $refs[0]::class);
    }

    public function testEqualPriorityOrdersAttributePositionBeforeServicePosition()
    {
        $builder = new ContainerBuilder();
        $builder->register('one')->addTag('role', ['key' => 'a'])->addTag('role', ['key' => 'b']);
        $builder->register('two')->addTag('role', ['key' => 'c'])->addTag('role', ['key' => 'd']);
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame(['a', 'c', 'b', 'd'], array_keys($refs));
        self::assertSame(['a' => 'one', 'c' => 'two', 'b' => 'one', 'd' => 'two'], array_map('strval', $refs));
    }

    public function testRepeatedIndexKeepsFirstPositionAndLastReference()
    {
        $builder = new ContainerBuilder();
        $builder->register('last')->addTag('role', ['key' => 'a', 'priority' => 0]);
        $builder->register('first')->addTag('role', ['key' => 'a', 'priority' => 5]);
        $builder->register('middle')->addTag('role', ['key' => 'b', 'priority' => 1]);
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame(['a' => 'last', 'b' => 'middle'], array_map('strval', $refs));
    }

    public function testDuplicateIndexWithinOneServiceKeepsTheFirstPriority()
    {
        $builder = new ContainerBuilder();
        $builder->register('one')->addTag('role', ['key' => 'a'])->addTag('role', ['key' => 'a', 'priority' => 100]);
        $builder->register('two')->addTag('role', ['key' => 'b', 'priority' => 50]);
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame(['b', 'a'], array_keys($refs));
    }

    public function testParameterIndexesPreserveTypedReferencesAndBinaryNames()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('alias', "item\0\xff");
        $builder->register('item', stdClass::class)->addTag('role', ['key' => '%alias%']);
        $builder->register('other', stdClass::class)->addTag('role', ['key' => 'other']);
        $refs = $this->findAndSortTaggedServices(new TaggedIteratorArgument('role', 'key'), $builder);
        self::assertSame(["item\0\xff", 'other'], array_keys($refs));
        self::assertInstanceOf(TypedReference::class, $refs["item\0\xff"]);
        self::assertSame(stdClass::class, $refs['other']->getType());
    }

    public function testNumericStringPrioritiesKeepPhpComparisonRules()
    {
        $builder = new ContainerBuilder();
        $builder->register('low')->addTag('role', ['priority' => '-5']);
        $builder->register('high')->addTag('role', ['priority' => '100']);
        $builder->register('mid')->addTag('role', ['priority' => 9]);
        self::assertSame(['high', 'mid', 'low'], array_map('strval', $this->findAndSortTaggedServices('role', $builder)));
    }

    public function testBeforeAndAfterReferToTheOriginalIdentifiers()
    {
        $builder = new ContainerBuilder();
        $builder->register('third')->addTag('role', ['after' => 'second']);
        $builder->register('second')->addTag('role');
        $builder->register('first')->addTag('role', ['before' => 'second']);
        self::assertSame(['first', 'second', 'third'], array_map('strval', $this->findAndSortTaggedServices('role', $builder)));
    }

    public function testMutatedPrioritiesAreReadAgain()
    {
        $builder = new ContainerBuilder();
        $first = $builder->register('one')->addTag('role', ['priority' => 10]);
        $builder->register('two')->addTag('role');
        $original = $this->findAndSortTaggedServices('role', $builder);
        $first->clearTag('role')->addTag('role', ['priority' => -10]);
        $next = $this->findAndSortTaggedServices('role', $builder);
        self::assertSame(['one', 'two'], array_map('strval', $original));
        self::assertSame(['two', 'one'], array_map('strval', $next));
        self::assertNotSame($original[0], $next[1]);
    }

    public function testRecursivePassMergesServiceAndIteratorExclusions()
    {
        $builder = new ContainerBuilder();
        $arg = new TaggedIteratorArgument('role', exclude: ['explicit']);
        $builder->register('self')->addTag('role')->addArgument($arg);
        $builder->register('explicit')->addTag('role', ['priority' => 6]);
        $builder->register('one')->addTag('role', ['priority' => -5]);
        $builder->register('two')->addTag('role');
        (new ResolveTaggedIteratorArgumentPass())->process($builder);
        self::assertSame(['two', 'one'], array_map('strval', $arg->getValues()));
    }

    public function testNonIndexedLookupUsesOnlyTheFirstOccurrence()
    {
        $builder = new ContainerBuilder();
        $builder->register('one')->addTag('role', ['priority' => -1])->addTag('role', ['priority' => 5]);
        $builder->register('two')->addTag('role');
        self::assertSame(['two', 'one'], array_map('strval', $this->findAndSortTaggedServices('role', $builder)));
        self::assertSame([], $this->findAndSortTaggedServices('role', $builder, ['one', 'two']));
    }
}
