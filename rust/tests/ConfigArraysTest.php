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
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\ScalarNode;

final class ConfigArraysTest extends TestCase
{
    public function testPluralWinsAndNullSingularIsUntouched()
    {
        $node = new ConfigArrayProbe('root');
        $node->setXmlRemappings([['item', 'items']]);
        self::assertSame(['items' => []], $node->xml(['item' => 1, 'items' => []]));
        self::assertSame(['item' => null], $node->xml(['item' => null]));
        self::assertSame(['items' => [false]], $node->xml(['item' => false, 'items' => null]));
        self::assertSame(['items' => [[]]], $node->xml(['item' => []]));
        self::assertSame(['items' => [['id' => 3]]], $node->xml(['item' => ['id' => 3]]));
    }

    public function testCurrentKeyControlsListShape()
    {
        $node = new ConfigArrayProbe('root');
        $node->setXmlRemappings([['rule', 'rules']]);
        $value = ['first' => true, -6 => false];
        self::assertSame(['rules' => [$value]], $node->xml(['rule' => $value]));
        next($value);
        self::assertSame(['rules' => $value], $node->xml(['rule' => $value]));
        self::assertSame(-6, key($value));
        next($value);
        self::assertSame(['rules' => [$value]], $node->xml(['rule' => $value]));
    }

    public function testLaterRulesSeeTheWorkingCopy()
    {
        $node = new ConfigArrayProbe('root');
        $node->setXmlRemappings([['0', '01'], ['01', '-1'], ['x', 'xs']]);
        $input = [0 => 'value', 'keep' => 3, 'x' => 'last'];
        self::assertSame(['keep' => 3, -1 => ['value'], 'xs' => ['last']], $node->xml($input));
        self::assertSame([0 => 'value', 'keep' => 3, 'x' => 'last'], $input);
        $node->setXmlRemappings([['same', 'same']]);
        self::assertSame([], $node->xml(['same' => [1]]));
    }

    public function testInvalidPluralStillRaisesProcessorError()
    {
        $node = new ConfigArrayProbe('root');
        $node->setXmlRemappings([['item', 'items'], ['entry', 'entries']]);
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Processor::normalizeConfig()');
        $node->xml(['item' => 'first', 'entry' => 2, 'entries' => 12]);
    }

    public function testWritesThroughReferencesArePreserved()
    {
        $node = new ConfigArrayProbe('root');
        $node->setXmlRemappings([['entry', 'entries']]);
        $plural = null;
        self::assertSame(['entries' => [2]], $node->xml(['entry' => 2, 'entries' => &$plural]));
        self::assertSame([2], $plural);
        $node->setIgnoreExtraKeys(true, false);
        $old = 'old';
        $fresh = 'new';
        $merged = $node->merge(['old' => &$old], ['extra' => &$fresh, 'old' => 'changed']);
        $fresh = 'later';
        self::assertSame('changed', $old);
        self::assertSame(['old' => 'changed', 'extra' => 'new'], $merged);
        self::assertNull(ReflectionReference::fromArrayElement($merged, 'extra'));
    }

    public function testExistingNullCountsAsAConflict()
    {
        $node = new ConfigArrayProbe('root');
        $node->setAllowNewKeys(false);
        $node->setIgnoreExtraKeys(true, false);
        self::assertSame(['x' => 1], $node->merge(['x' => null], ['x' => 1]));
        $node->setIgnoreExtraKeys(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('merge() expects a normalized config array.');
        $node->merge(['x' => null], ['x' => 1]);
    }

    public function testDisallowedNewKeyKeepsPath()
    {
        $node = new ConfigArrayProbe('root');
        $node->setAllowNewKeys(false);
        $node->setIgnoreExtraKeys(true, false);
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('for path "root"');
        $node->merge(['x' => 1], ['x' => 2, 'new' => 3]);
    }

    public function testNewChildEnablesItselfAndKeepsOrder()
    {
        $node = new ConfigArrayProbe('root');
        $child = new ArrayNode('nested');
        $node->addChild($child);
        $child->setAttribute('auto_enable', true);
        $node->setAttribute('auto_enable', true);
        self::assertSame(['before' => 1, 'nested' => ['enabled' => true], 'enabled' => true], $node->merge([], ['before' => 1, 'nested' => []]));
        self::assertSame(['enabled' => null], $node->merge(['enabled' => null], []));
        self::assertSame(['enabled' => false], $node->merge([], ['enabled' => false]));
        self::assertSame(['enabled' => true], $node->merge([], []));
    }

    public function testExistingChildIsMergedExactlyOnce()
    {
        $node = new ConfigArrayProbe('root');
        $child = new class('name') extends ScalarNode {
            public array $calls = [];

            protected function mergeValues(mixed $leftSide, mixed $rightSide): mixed
            {
                $this->calls[] = [$leftSide, $rightSide];

                return $leftSide.$rightSide;
            }
        };
        $node->addChild($child);
        self::assertSame(['name' => 'ab', 2 => true], $node->merge(['name' => 'a'], [2 => true, 'name' => 'b']));
        self::assertSame([['a', 'b']], $child->calls);
    }

    public function testAttributeOverrideControlsAutoEnable()
    {
        $node = new class('root') extends ArrayNode {
            public array $reads = [];

            public function getAttribute(string $key, mixed $default = null): mixed
            {
                $this->reads[] = $key;

                return 'auto_enable' === $key;
            }
        };
        self::assertSame(['name' => 'a', 'enabled' => true], $node->merge([], ['name' => 'a']));
        self::assertSame(['auto_enable'], $node->reads);
    }

    public function testObjectIdentitySurvivesBothOperations()
    {
        $node = new ConfigArrayProbe('root');
        $node->setXmlRemappings([['obj', 'objects']]);
        $object = new stdClass();
        $object->self = $object;
        $weak = WeakReference::create($object);
        $merged = $node->merge([], $node->xml(['obj' => $object]));
        self::assertSame($object, $merged['objects'][0]);
        unset($object, $merged);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}

final class ConfigArrayProbe extends ArrayNode
{
    public function xml(array $input): array
    {
        return $this->remapXml($input);
    }
}
