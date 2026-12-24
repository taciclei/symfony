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
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

final class AutoconfigurationRulesTest extends TestCase
{
    public function testInheritedRulesKeepRegistrationOrderAndAliases()
    {
        $pass = new ResolveInstanceofConditionalsPass();
        $filter = new ReflectionMethod($pass, 'filterAutoconfigured');
        $rules = $types = $pending = $expected = [];
        foreach (['PendingRule', RuleRight::class, Countable::class, 'RuleAlias', RuleParent::class, 'RULEBASE', RuleLeft::class, RuleClient::class, 'ruleleft', 'RULEPARENT', 'RULECLIENT', 'RuleBase', 'ruleright', 'OtherPending'] as $key) {
            $rules[$key] = new ChildDefinition('');
            if (!class_exists($key, false) && !interface_exists($key, false)) {
                $pending[$key] = true;
            } else {
                $types[strtolower((new ReflectionClass($key))->name)][] = $key;
            }
            if (!in_array($key, [Countable::class, 'RULECLIENT'], true)) {
                $expected[$key] = $rules[$key];
            }
        }
        (new ReflectionProperty($pass, 'loadedRuleTypes'))->setValue($pass, $types);
        (new ReflectionProperty($pass, 'unresolvedRuleTypes'))->setValue($pass, $pending);
        $builder = new ContainerBuilder();
        $filter->invoke($pass, $builder, RuleParent::class, $rules);
        $this->assertSame($expected, $filter->invoke($pass, $builder, RuleClient::class, $rules));
        $this->assertSame($expected, $filter->invoke($pass, $builder, RuleClient::class, array_reverse($rules, true)));
    }

    public function testOriginalKeysSurviveHolesAndSharedValues()
    {
        $pass = new ResolveInstanceofConditionalsPass();
        $merge = new ReflectionMethod($pass, 'mergeConditionals');
        $builder = new ContainerBuilder();
        $child = new ChildDefinition('');
        $other = new ChildDefinition('');
        $rules = [RuleRight::class => $child, 'hole' => $other, RuleLeft::class => $child];
        unset($rules['hole']);
        $local = [RuleRight::class => $other, RuleBase::class => $other];
        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame([RuleRight::class => [$child, $other], RuleLeft::class => [$child], RuleBase::class => [$other]], $merge->invoke($pass, $rules, $local, $builder));
        }
    }

    public function testMissingClassStillKeepsAnExactMatch()
    {
        $pass = new ResolveInstanceofConditionalsPass();
        (new ReflectionProperty($pass, 'loadedRuleTypes'))->setValue($pass, ['ruleleft' => [RuleLeft::class]]);
        $rules = [RuleLeft::class => new ChildDefinition(''), 'MyMissingService' => new ChildDefinition('')];
        $filter = new ReflectionMethod($pass, 'filterAutoconfigured');
        $this->assertSame(['MyMissingService' => $rules['MyMissingService']], $filter->invoke($pass, new ContainerBuilder(), 'MyMissingService', $rules));
    }

    public function testTagSpecificityAndRepeatedUseOfThePass()
    {
        $pass = new ResolveInstanceofConditionalsPass();
        foreach (['first', 'second'] as $label) {
            $builder = new ContainerBuilder();
            foreach ([RuleRight::class, RuleParent::class, RuleBase::class, RuleLeft::class] as $name) {
                $builder->registerForAutoconfiguration($name)->addTag($label, ['key' => $name]);
            }
            foreach (['a', 'b'] as $id) {
                $builder->register($id, RuleClient::class)->setAutoconfigured(true);
            }
            $pass->process($builder);
            foreach (['a', 'b'] as $id) {
                $this->assertSame([RuleParent::class, RuleLeft::class, RuleRight::class, RuleBase::class], array_column($builder->getDefinition($id)->getTag($label), 'key'));
            }
            $this->assertSame([], (new ReflectionProperty($pass, 'matchingRules'))->getValue($pass));
        }
    }

    public function testExplicitRulesStillValidateUnknownTypesInOrder()
    {
        $pass = new ResolveInstanceofConditionalsPass();
        $merge = new ReflectionMethod($pass, 'mergeConditionals');
        $builder = new class extends ContainerBuilder {
            public array $seen = [];

            public function getReflectionClass(?string $class, bool $throw = true): ?ReflectionClass
            {
                $this->seen[] = [$class, $throw];

                return parent::getReflectionClass($class, $throw);
            }
        };
        $rules = [RuleLeft::class => new ChildDefinition('')];
        $local = $rules + ['UnknownExplicitRule' => new ChildDefinition(''), RuleRight::class => new ChildDefinition('')];
        $merge->invoke($pass, $rules, [], $builder);
        try {
            $merge->invoke($pass, $rules, $local, $builder);
            $this->fail('An unknown explicit rule should have been rejected.');
        } catch (RuntimeException $e) {
            $this->assertSame('"UnknownExplicitRule" is set as an "instanceof" conditional, but it does not exist.', $e->getMessage());
        }
        $this->assertSame([[RuleLeft::class, true], ['UnknownExplicitRule', true]], $builder->seen);
    }
}

interface RuleBase
{
}

interface RuleLeft extends RuleBase
{
}

interface RuleRight extends RuleBase
{
}

class RuleParent implements RuleLeft
{
}

final class RuleClient extends RuleParent implements RuleRight
{
}

class_alias(RuleLeft::class, 'RuleAlias');
