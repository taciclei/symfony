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
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Exception\DuplicateKeyException;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\Config\Definition\Exception\UnsetKeyException;
use Symfony\Component\Config\Definition\FloatNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\ScalarNode;
use Symfony\Component\Config\Definition\VariableNode;

final class ConfigNormalizationTest extends TestCase
{
    public function testUnknownOptionsKeepTheirOrderOrDisappear()
    {
        $node = new ArrayNode('root');
        $field = new ScalarNode('flag');
        $field->addEquivalentValue(null, false);
        $field->addEquivalentValue(false, 'off');
        $node->addChild($field);
        $node->setIgnoreExtraKeys(true, true);
        $input = ['first' => 0, 'flag' => null, 'last' => true];
        self::assertSame(['flag' => 'off'], $node->normalize($input));
        $node->setIgnoreExtraKeys(true, false);
        self::assertSame(['first' => 0, 'flag' => 'off', 'last' => true], $node->normalize($input));
        self::assertSame(['flag' => 0], $node->normalize(['flag' => 0]));
    }

    public function testARejectedChildPreservesCallbacksAndErrorPaths()
    {
        $root = new ArrayNode('root');
        $root->addChild(new FloatNode('number'));
        $custom = new VariableNode('callback');
        $seen = [];
        $custom->setNormalizationClosures([static function ($value) use (&$seen) {
            $seen[] = $value;
            throw new UnsetKeyException('omit');
        }]);
        $root->addChild($custom);
        $root->addChild(new IntegerNode('size', $root));
        self::assertSame(['number' => 3], $root->normalize(['number' => 3, 'callback' => 1]));
        try {
            $root->normalize(['number' => 3, 'callback' => 2, 'size' => '3']);
            self::fail('An integer node accepted a string.');
        } catch (InvalidTypeException $e) {
            self::assertSame('root.size', $e->getPath());
        }
        self::assertSame([1, 2], $seen);
    }

    public function testPlaceholderValidationPrecedesReplacement()
    {
        $root = new ArrayNode('root');
        $field = new IntegerNode('size');
        $field->addEquivalentValue('dynamic', 12);
        $root->addChild($field);
        BaseNode::setPlaceholder('dynamic', ['int' => 7]);
        try {
            self::assertSame(['size' => 'dynamic'], $root->normalize(['size' => 'dynamic']));
        } finally {
            BaseNode::resetPlaceholders();
        }
        self::assertSame(['size' => 12], $root->normalize(['size' => 'dynamic']));
    }

    public function testPrototypePreservesKeysAndUpdatesItsLastName()
    {
        $items = new PrototypedArrayNode('items');
        $items->setPrototype($field = new ScalarNode('field'));
        $field->addEquivalentValue(false, 'off');
        self::assertSame([3, 'off'], $items->normalize([3, false]));
        self::assertSame('1', $field->getName());
        $items->setKeyAttribute('id');
        $rows = [['id' => '01', 'value' => false], ['id' => '-4', 'value' => null]];
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['01' => 'off', -4 => null], $items->normalize($rows));
            self::assertSame('-4', $field->getName());
        }
        self::assertSame('01', $rows[0]['id']);
        self::assertSame([], $items->normalize([]));
        self::assertSame('-4', $field->getName());

        try {
            $items->normalize([['id' => '1', 'value' => 'a'], ['id' => 1, 'value' => 'b']]);
            self::fail('Equivalent keys must conflict.');
        } catch (DuplicateKeyException $e) {
            self::assertSame('items', $e->getPath());
            self::assertSame('1', $field->getName());
        }
    }

    public function testPrototypeFailureKeepsTheFailingName()
    {
        $items = new PrototypedArrayNode('items');
        $items->setPrototype($field = new IntegerNode('field', $items));
        try {
            $items->normalize(['first' => 1, 'bad' => '2', 'other' => 3]);
            self::fail('Expected a type error.');
        } catch (InvalidTypeException $e) {
            self::assertSame('items.bad', $e->getPath());
        }
        self::assertSame('bad', $field->getName());
    }

    public function testFinalizationChecksTheMinimumAfterUnsettingElements()
    {
        $items = new PrototypedArrayNode('items');
        $items->setPrototype($field = new VariableNode('entry'));
        $items->setMinNumberOfElements(2);
        self::assertSame(['a' => 2, 'b' => 1], $items->finalize(['a' => 2, 'b' => 1]));
        self::assertSame('b', $field->getName());
        $seen = [];
        $field->setFinalValidationClosures([static function ($v) use (&$seen) {
            $seen[] = $v;
            if (0 === $v) {
                throw new UnsetKeyException('skip');
            }

            return $v;
        }]);
        try {
            $items->finalize([2, 0]);
            self::fail('Expected a missing element.');
        } catch (InvalidConfigurationException $e) {
            self::assertSame('items', $e->getPath());
        }
        self::assertSame([2, 0], $seen);
        self::assertSame('1', $field->getName());
    }

    public function testPrototypeDefaultsShareOneEvaluation()
    {
        $items = new PrototypedArrayNode('items');
        $items->setPrototype($field = new VariableNode('entry'));
        $calls = 0;
        $object = new stdClass();
        $field->setDefaultValue(static function () use (&$calls, $object) {
            ++$calls;

            return $object;
        });
        $items->setAddChildrenIfNoneSet(['a', 'a', '2']);
        self::assertSame([$object, $object, $object], $items->getDefaultValue());
        $items->setKeyAttribute('id');
        self::assertSame(['a' => $object, 2 => $object], $items->getDefaultValue());
        self::assertSame(2, $calls);
    }

    public function testAppendUsesNextFreeIndexAndCopiesRightHandReferencesByValue()
    {
        $items = new PrototypedArrayNode('items');
        $items->setPrototype(new VariableNode('entry'));
        $ref = 20;
        $left = [4 => &$ref, 11 => 2];
        unset($left[11]);
        $out = $items->merge($left, [&$ref, 3]);
        self::assertSame([4 => 20, 12 => 20, 13 => 3], $out);
        $ref = 21;
        self::assertSame([4 => 21, 12 => 20, 13 => 3], $out);
        self::assertSame([4 => 21], $left);
    }

    public function testEmptyMergeAndFinalizationHaveDifferentCursorSemantics()
    {
        $items = new PrototypedArrayNode('items');
        $items->setPrototype(new VariableNode('entry'));
        $input = [8 => 'keep', 9 => 'drop'];
        unset($input[9]);
        next($input);
        self::assertNull(key($items->merge($input, [])));
        self::assertSame(8, key($items->finalize($input)));
        self::assertNull(key($input));
    }

    public function testCustomPrototypeSeesEachNameBeforeNormalization()
    {
        $items = new PrototypedArrayNode('items');
        $field = new class('field') extends VariableNode {
            public array $seen = [];

            public function setName(string $name): void
            {
                $this->seen[] = $name;
                parent::setName($name);
            }
        };
        $items->setPrototype($field);
        $values = ['a' => 2, 'b' => true];
        self::assertSame($values, $items->normalize($values));
        self::assertSame($values, $items->finalize($values));
        self::assertSame(['a', 'b', 'a', 'b'], $field->seen);
    }
}
