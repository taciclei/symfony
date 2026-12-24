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
use Symfony\Component\Config\Definition\BooleanNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\Config\Definition\Exception\UnsetKeyException;
use Symfony\Component\Config\Definition\FloatNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\ScalarNode;
use Symfony\Component\Config\Definition\VariableNode;

final class ConfigDefaultsTest extends TestCase
{
    public function testMissingAndExplicitNullAreDifferent()
    {
        $node = new ArrayNode('root');
        $node->setAddIfNotSet(true);
        $node->addChild(new VariableNode('absent'));
        $option = new ScalarNode('name');
        $option->setDefaultValue('default');
        $node->addChild($option);
        $option = new VariableNode('other');
        $option->setDefaultValue(null);
        $node->addChild($option);
        self::assertSame(['name' => 'default', 'other' => null], $node->getDefaultValue());
        self::assertSame(['name' => null, 'other' => null], $node->finalize(['name' => null]));
        self::assertSame(['extra' => 7, 'name' => 'default', 'other' => null], $node->finalize(['extra' => 7]));
    }

    public function testRequiredChildIsCheckedBeforeApplyingItsDefault()
    {
        $node = new ArrayNode('root');
        $node->setAddIfNotSet(true);
        $option = new ScalarNode('name');
        $option->setDefaultValue('default');
        $option->setRequired(true);
        $option->setInfo('Enter a name.');
        $node->addChild($option);
        self::assertSame(['name' => 'default'], $node->getDefaultValue());
        self::assertSame(['name' => null], $node->finalize(['name' => null]));
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The child config "name" under "root" must be configured: Enter a name.');
        $node->finalize([]);
    }

    public function testNestedDefaultsAreCollectedWithoutFinalizingMissingChildren()
    {
        $node = new ArrayNode('root');
        $node->setAddIfNotSet(true);
        $group = new ArrayNode('settings');
        $group->setAddIfNotSet(true);
        $group->addChild(new ArrayNode('absent'));
        $option = new ScalarNode('field');
        $option->setRequired(true);
        $option->setDefaultValue('fallback');
        $group->addChild($option);
        $node->addChild($group);
        self::assertSame(['settings' => ['field' => 'fallback']], $node->getDefaultValue());
        self::assertSame($node->getDefaultValue(), $node->finalize([]));
        self::assertSame(['settings' => ['field' => false]], $node->finalize(['settings' => ['field' => false]]));
        $this->expectException(InvalidConfigurationException::class);
        $node->finalize(['settings' => []]);
    }

    public function testNestedExistingArraysKeepKeysAndReceiveDefaults()
    {
        $node = new ArrayNode('root');
        $group = new ArrayNode('settings');
        foreach (['0', '01', '-3'] as $name) {
            $field = new ScalarNode($name);
            $field->setDefaultValue($name);
            $group->addChild($field);
        }
        $node->addChild($group);
        $input = ['settings' => ['01' => null, 'keep' => 2]];
        self::assertSame(['settings' => ['01' => null, 'keep' => 2, 0 => '0', -3 => '-3']], $node->finalize($input));
        self::assertSame(['settings' => ['01' => null, 'keep' => 2]], $input);
    }

    public function testDefaultFactoriesRunOnceAndSeeEarlierChanges()
    {
        $node = new ArrayNode('root');
        $node->setAddIfNotSet(true);
        $first = new ScalarNode('first');
        $first->setDefaultValue('fixed');
        $node->addChild($first);
        $lazy = new VariableNode('lazy');
        $last = new VariableNode('last');
        $calls = 0;
        $lazy->setDefaultValue(static function () use ($last, &$calls) {
            $last->setDefaultValue(++$calls);

            return 'computed';
        });
        $node->addChild($lazy);
        $node->addChild($last);
        self::assertSame(['first' => 'fixed', 'lazy' => 'computed', 'last' => 1], $node->getDefaultValue());
        self::assertSame(['first' => 'fixed', 'lazy' => 'computed', 'last' => 2], $node->finalize([]));
        self::assertSame(['lazy' => null, 'first' => 'fixed', 'last' => 2], $node->finalize(['lazy' => null]));
        self::assertSame(2, $calls);
    }

    public function testOverriddenDefaultsRemainDynamic()
    {
        $node = new ArrayNode('root');
        $node->setAddIfNotSet(true);
        $child = new class('a') extends ScalarNode {
            public array $calls = [];

            public function hasDefaultValue(): bool
            {
                $this->calls[] = 'has';

                return true;
            }

            public function getDefaultValue(): mixed
            {
                $this->calls[] = 'get';

                return count($this->calls);
            }
        };
        $node->addChild($child);
        self::assertSame(['a' => 2], $node->getDefaultValue());
        self::assertSame(['a' => 4], $node->finalize([]));
        self::assertSame(['has', 'get', 'has', 'get'], $child->calls);
    }

    public function testValidationUpdatesReferencesAndMayUnsetKeys()
    {
        $node = new ArrayNode('root');
        $option = new ScalarNode('name');
        $option->setFinalValidationClosures([static fn ($name) => strtoupper($name)]);
        $node->addChild($option);
        $other = new ScalarNode('skip');
        $other->setFinalValidationClosures([static fn () => throw new UnsetKeyException('skip')]);
        $node->addChild($other);
        $value = 'hello';
        self::assertSame(['name' => 'HELLO'], $node->finalize(['name' => &$value, 'skip' => true]));
        self::assertSame('HELLO', $value);
    }

    public function testNonEmptyScalarAndNullableBoolean()
    {
        $node = new ArrayNode('root');
        $option = new ScalarNode('scalar');
        $option->setAllowEmptyValue(false);
        $node->addChild($option);
        $node->addChild(new BooleanNode('flag', nullable: true));
        foreach ([0, false, '0'] as $value) {
            $input = ['scalar' => $value, 'flag' => null];
            self::assertSame($input, $node->finalize($input));
        }
        $this->expectException(InvalidConfigurationException::class);
        $node->finalize(['scalar' => '']);
    }

    public function testExplicitNullDoesNotMakeAnOrdinaryBooleanNullable()
    {
        $node = new ArrayNode('root');
        $child = new BooleanNode('flag');
        $child->setDefaultValue(null);
        $node->addChild($child);
        self::assertSame(['flag' => null], $node->finalize([]));
        $this->expectException(InvalidTypeException::class);
        $node->finalize(['flag' => null]);
    }

    public function testNumericTypesAndBounds()
    {
        $node = new ArrayNode('root');
        $node->addChild(new FloatNode('ratio'));
        $node->addChild(new IntegerNode('quantity', min: 2));
        self::assertSame(['ratio' => 1], $node->finalize(['ratio' => 1]));
        self::assertSame(['ratio' => 0.5, 'quantity' => 2], $node->finalize(['ratio' => 0.5, 'quantity' => 2]));
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('too small');
        $node->finalize(['quantity' => 1]);
    }

    public function testDynamicPlaceholdersStillResolveBeforeValidation()
    {
        $node = new ArrayNode('root');
        $option = new IntegerNode('port');
        $option->setAttribute('resolves_at_compile_time', true);
        $node->addChild($option);
        $calls = [];
        BaseNode::setPlaceholderResolver(static function ($value, $path) use (&$calls) {
            $calls[] = [$value, $path];

            return 8080;
        });
        try {
            self::assertSame(['port' => 8080], $node->finalize(['port' => '%dynamic%']));
            self::assertSame([['%dynamic%', 'port']], $calls);
        } finally {
            BaseNode::setPlaceholderResolver(null);
        }
    }

    public function testObjectDefaultsCanBeCollected()
    {
        $node = new ArrayNode('root');
        $child = new VariableNode('value');
        $object = new stdClass();
        $object->root = $node;
        $child->setDefaultValue($object);
        $node->addChild($child);
        $weak = WeakReference::create($object);
        self::assertSame(['value' => $object], $node->finalize([]));
        unset($object, $child, $node);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
