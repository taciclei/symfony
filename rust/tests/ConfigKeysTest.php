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
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\ScalarNode;

final class ConfigKeysTest extends TestCase
{
    public function testCollisionUsesOriginalInputAndIncludesNull()
    {
        $node = new ConfigKeyProbe('root');
        foreach ([['a-b' => 'value', 'a_b' => null], ['a_b' => null, 'a-b' => 'value']] as $input) {
            self::assertSame($input, $node->prepare($input));
        }
        self::assertSame(['a-b_c' => 1, 'a__c' => 2], $node->prepare(['a-b_c' => 1, 'a--c' => 2]));
    }

    public function testArbitraryBytesAndLongNames()
    {
        $node = new ConfigKeyProbe('root');
        $key = str_repeat("a-\0\xFF-", 40);
        self::assertSame(["\0_\xFF" => 1, str_repeat("a_\0\xFF_", 40) => 2], $node->prepare(["\0-\xFF" => 1, $key => 2]));
    }

    public function testNegativeIntegerKeysAndConflicts()
    {
        $node = new ConfigKeyProbe('root');
        $input = [-42 => 1, '_42' => null, -3 => 2, '-03' => 3, \PHP_INT_MIN => 4, 8 => 5];
        self::assertSame([-42 => 1, '_42' => null, '_3' => 2, '_03' => 3, str_replace('-', '_', (string) \PHP_INT_MIN) => 4, 8 => 5], $node->prepare($input));
    }

    public function testRebuildingSparseArraysResetsTheCursorAndAppendIndex()
    {
        $node = new ConfigKeyProbe('root');
        $input = [1, 2, 3, 99 => 4];
        unset($input[1], $input[99]);
        next($input);
        $result = $node->prepare($input);
        self::assertSame(0, key($result));
        self::assertSame(2, key($input));
        $result[] = 4;
        self::assertSame([0 => 1, 2 => 3, 3 => 4], $result);

        unset($input[0], $input[2]);
        $empty = $node->prepare($input);
        $empty[] = 5;
        self::assertSame([5], $empty);
    }

    public function testDereferencesOnlyTheOuterArray()
    {
        $node = new ConfigKeyProbe('root');
        $object = new stdClass();
        $data = 'before';
        $input = ['first-key' => &$data, 'nested' => ['inner-key' => &$data], 'object' => $object];
        $result = $node->prepare($input);
        $data = 'after';
        self::assertSame('before', $result['first_key']);
        self::assertSame('after', $result['nested']['inner-key']);
        self::assertSame($object, $result['object']);
        self::assertSame('after', $input['first-key']);
    }

    public function testWrapperComesBeforeSiblingsAndKeepsTheirInputOrder()
    {
        $node = $this->wrappingNode();
        $object = new stdClass();
        $input = ['other' => 1, 'later-field' => false, 8 => $object, 'first' => null, 'item-name' => 3];
        self::assertSame(['items' => ['other' => 1, 8 => $object, 'item_name' => 3], 'later_field' => false, 'first' => null], $node->prepare($input));
        self::assertSame(['items' => [], 'first' => null], $node->prepare(['first' => null]));
        self::assertSame(['items' => []], $node->prepare([]));
    }

    public function testExplicitNullWrapperAndXmlSingularKeepTheFlatForm()
    {
        $node = $this->wrappingNode();
        $node->setXmlRemappings([['item', 'items'], ['child', 'children']]);
        self::assertSame(['child' => 1, 'item' => null, 'some_name' => 2], $node->prepare(['child' => 1, 'item' => null, 'some-name' => 2]));
        self::assertSame(['items' => null, 'other' => 2], $node->prepare(['items' => null, 'other' => 2]));
        self::assertSame(['items' => ['other' => 2], 'child' => 1], $node->prepare(['child' => 1, 'other' => 2]));
    }

    public function testDisabledNormalizationKeepsReferenceCellsDuringGrouping()
    {
        $node = $this->wrappingNode();
        $node->setNormalizeKeys(false);
        $cell = 'original';
        $result = $node->prepare(['a-b' => &$cell, 'first' => &$cell]);
        $cell = 'updated';
        self::assertSame(['items' => ['a-b' => 'updated'], 'first' => 'updated'], $result);
    }

    public function testWrapperIsReadAfterKeyNormalization()
    {
        $node = new class('root') extends ConfigKeyProbe {
            public int $calls = 0;

            public function getAttribute(string $key, mixed $default = null): mixed
            {
                if ('wraps_arrays_into' === $key) {
                    return 1 === ++$this->calls ? 'items' : null;
                }

                return parent::getAttribute($key, $default);
            }
        };
        $node->addChild(new ArrayNode('items'));
        self::assertSame(['items' => ['a_b' => 1]], $node->prepare(['a-b' => 1]));
        self::assertSame(['a_b' => 1], $node->prepare(['a-b' => 1]));
        self::assertFalse($node->prepare(false));
        self::assertSame(2, $node->calls);
    }

    public function testFullNormalizationWithPrototypedChildren()
    {
        $root = new ArrayNode('root');
        $rows = new PrototypedArrayNode('rows');
        $row = new ArrayNode('row');
        $row->addChild(new ScalarNode('display_name'));
        $rows->setPrototype($row);
        $root->addChild($rows);
        $root->setAttribute('wraps_arrays_into', 'rows');
        self::assertSame(['rows' => [['display_name' => 'Ada'], ['display_name' => 'Lin']]], $root->normalize([['display-name' => 'Ada'], ['display-name' => 'Lin']]));
    }

    private function wrappingNode(): ConfigKeyProbe
    {
        $node = new ConfigKeyProbe('root');
        foreach (['items', 'first', 'later_field', 'children'] as $name) {
            $node->addChild(new ArrayNode($name));
        }
        $node->setAttribute('wraps_arrays_into', 'items');

        return $node;
    }
}

class ConfigKeyProbe extends ArrayNode
{
    public function prepare(mixed $value): mixed
    {
        return $this->preNormalize($value);
    }
}
