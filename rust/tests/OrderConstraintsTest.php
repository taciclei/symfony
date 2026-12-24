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
use Symfony\Component\DependencyInjection\Compiler\BeforeAfterSorter;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class OrderConstraintsTest extends TestCase
{
    public function testPriorityPropagatesAlongTheWholeChain()
    {
        $ids = [];
        $constraints = [];
        for ($i = 0; $i < 48; ++$i) {
            $ids[] = 'id.'.$i;
            if ($i) {
                $constraints['id.'.($i - 1)]['before'][] = 'id.'.$i;
            }
        }
        $seed = array_fill_keys($ids, null);
        $seed['id.47'] = \PHP_INT_MAX;
        self::assertSame(array_fill_keys($ids, \PHP_INT_MAX), BeforeAfterSorter::sortWithPriorities($seed, $constraints));
    }

    public function testNegativeBoundPropagatesBackToTheFirstRegisteredItem()
    {
        $items = ['first' => null, 'second' => null, 'third' => null, 'last' => \PHP_INT_MIN];
        $constraints = ['first' => ['after' => ['second']], 'second' => ['after' => ['third']], 'third' => ['after' => ['last']]];
        self::assertSame(array_fill_keys(['last', 'third', 'second', 'first'], \PHP_INT_MIN), BeforeAfterSorter::sortWithPriorities($items, $constraints));
    }

    public function testBinaryAliasesKeepTheOrderOfTheirTargets()
    {
        $alias = "group\0\xff";
        $ids = ['one', 'two', 'three'];
        $constraints = ['one' => ['after' => [$alias, $alias]]];
        self::assertSame(['three', 'two', 'one'], BeforeAfterSorter::sort($ids, $constraints, [$alias => ['three', 'two', 'missing']]));
    }

    public function testAFreeItemTakesTheClosestAllowedPriorityToZero()
    {
        $edges = ['free' => ['after' => ['high'], 'before' => ['low']]];
        foreach ([[8, 2, 2], [8, -1, 0], [-3, -10, -3]] as [$high, $low, $expected]) {
            $result = BeforeAfterSorter::sortWithPriorities(['free' => null, 'low' => $low, 'high' => $high], $edges);
            self::assertSame(['high' => $high, 'free' => $expected, 'low' => $low], $result);
        }
    }

    public function testRevisitingAnAlreadyCompletedPredecessorDoesNotMoveIt()
    {
        $edges = ['a' => ['after' => ['c', 'd']], 'b' => ['after' => ['d', 'c']], 'd' => ['after' => ['e']]];
        self::assertSame(['c', 'e', 'd', 'a', 'b'], BeforeAfterSorter::sort(['a', 'b', 'c', 'd', 'e'], $edges));
    }

    public function testCycleIsReportedBeforeAConflictingPriority()
    {
        $seed = ['low' => -10, 'high' => 10, 'free' => null];
        $edges = ['low' => ['before' => ['high']], 'high' => ['before' => ['free']], 'free' => ['before' => ['low']]];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cycle detected in the "before"/"after" constraints');
        BeforeAfterSorter::sortWithPriorities($seed, $edges);
    }

    public function testContradictionReportsBothImmediateNeighbors()
    {
        $seed = ['free' => null, 'high' => 10, 'low' => -10];
        $edges = ['free' => ['before' => ['high'], 'after' => ['low']]];
        try {
            BeforeAfterSorter::sortWithPriorities($seed, $edges);
            self::fail('Expected conflicting priorities.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('at least 10 to run before "high"', $e->getMessage());
            self::assertStringContainsString('at most -10 to run after "low"', $e->getMessage());
        }
    }

    public function testCustomDirectionsWithUnknownTargetsAndSelfReferences()
    {
        $items = ['a' => 0, 'b' => null, 'c' => 0];
        $edges = ['a' => ['around' => ['a', 'missing', 'c']], 'unknown' => ['within' => ['b']]];
        self::assertSame(['c' => 0, 'a' => 0, 'b' => 0], BeforeAfterSorter::sortWithPriorities($items, $edges, [], 'within', 'around'));
    }

    public function testAssociativeSeedAndEmptyConstraintsKeepTheirKeys()
    {
        $ids = [4 => 'b', 7 => 'a'];
        self::assertSame($ids, BeforeAfterSorter::sort($ids, []));
        self::assertSame(['b', 'a'], BeforeAfterSorter::sort($ids, ['other' => ['before' => ['a']]]));
        self::assertSame([], BeforeAfterSorter::sortWithPriorities([], []));
    }

    public function testAliasExpansionIsReadAgainAfterACycle()
    {
        $edges = ['a' => ['after' => ['group']], 'b' => ['after' => ['a']]];
        try {
            BeforeAfterSorter::sort(['a', 'b', 'c'], $edges, ['group' => ['b']]);
            self::fail('Expected a cycle.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('"a" -> "b" -> "a"', $e->getMessage());
        }
        self::assertSame(['c', 'a', 'b'], BeforeAfterSorter::sort(['a', 'b', 'c'], $edges, ['group' => ['c']]));
    }
}
