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
use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterAutoconfigureAttributesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class AttributeTargetsTest extends TestCase
{
    public function testAllTargetsAndNamedUnionKeepCallbackOrder()
    {
        $record = static function (ChildDefinition $rule, ServiceHint $hint, Reflector $site) {
            $rule->addTag('seen', ['key' => $hint->key, 'site' => $site->getName()]);
        };
        $union = static function (ChildDefinition $rule, ServiceHint $hint, ReflectionParameter|ReflectionMethod $site) {
            $rule->addTag('seen', ['key' => 'additional', 'site' => $site->getName()]);
        };
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(ServiceHint::class, $record);
        $container->registerAttributeForAutoconfiguration(ServiceHint::class, $union);
        $service = $container->register('client', TargetClient::class)->setAutoconfigured(true);
        (new AttributeAutoconfigurationPass())->process($container);

        $rule = $service->getInstanceofConditionals()[TargetClient::class];
        $this->assertSame([
            ['key' => 'class', 'site' => TargetClient::class],
            ['key' => 'constructor', 'site' => 'name'],
            ['key' => 'additional', 'site' => 'name'],
            ['key' => 'method', 'site' => 'setValue'],
            ['key' => 'additional', 'site' => 'setValue'],
            ['key' => 'argument', 'site' => 'value'],
            ['key' => 'additional', 'site' => 'value'],
            ['key' => 'property', 'site' => 'title'],
        ], $rule->getTag('seen'));
    }

    public function testReflectorIncludesParametersOnSuccessiveContainers()
    {
        foreach (['first', 'second'] as $name) {
            $container = new ContainerBuilder();
            $container->registerAttributeForAutoconfiguration(ServiceHint::class, static function ($rule, $hint, Reflector $site) {
                if ($site instanceof ReflectionParameter) {
                    $rule->addTag('argument', ['name' => $site->getName()]);
                }
            });
            $service = $container->register($name, TargetClient::class)->setAutoconfigured(true);
            (new AttributeAutoconfigurationPass())->process($container);
            $this->assertArrayHasKey(TargetClient::class, $service->getInstanceofConditionals());
            $rule = $service->getInstanceofConditionals()[TargetClient::class];
            $this->assertSame([['name' => 'name'], ['name' => 'value']], $rule->getTag('argument'));
        }
    }

    public function testLoneReflectorDiffersFromAReflectorInAUnion()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(ServiceHint::class, static function ($rule, $hint, ReflectionClass $site) {});
        $container->registerAttributeForAutoconfiguration(ServiceHint::class, static function ($rule, $hint, Reflector|ReflectionProperty $site) {
            $rule->addTag('found', ['name' => $site->getName()]);
        });
        $service = $container->register('client', TargetClient::class)->setAutoconfigured(true);
        (new AttributeAutoconfigurationPass())->process($container);

        $rule = $service->getInstanceofConditionals()[TargetClient::class];
        $this->assertSame([['name' => 'title']], $rule->getTag('found'));
    }

    public function testAncestorCacheKeepsAliasesAndCallableIdentity()
    {
        $pass = new AttributeAutoconfigurationPass();
        $lookup = new ReflectionMethod($pass, 'findConfigurators');
        $handler = static function () {};
        $table = [ServiceHint::class => [$handler]];
        $original = $table;
        $result = $lookup->invokeArgs($pass, [&$table, 'TargetHintAlias']);
        $this->assertSame([ServiceHint::class, MiddleHint::class, SpecificHint::class, 'TargetHintAlias'], array_keys($table));
        $this->assertSame($handler, $result[0]);
        $this->assertSame([ServiceHint::class => [$handler]], $original);
        $table = $original + [MiddleHint::class => []];
        $this->assertSame([], $lookup->invokeArgs($pass, [&$table, 'TargetHintAlias']));
        $this->assertSame([], $table[SpecificHint::class]);
    }

    public function testIntegerStringAliasFollowsPhpArrayKeyRules()
    {
        $pass = new AttributeAutoconfigurationPass();
        $lookup = new ReflectionMethod($pass, 'findConfigurators');
        $table = [ServiceHint::class => []];
        $lookup->invokeArgs($pass, [&$table, SpecificHint::class]);
        $this->assertSame([], $lookup->invokeArgs($pass, [&$table, '2147483199']));
        $this->assertSame(2147483199, array_key_last($table));
        $this->assertArrayHasKey(2147483199, $table);
    }

    public function testMissingAttributeIsAutoloadedOncePerMap()
    {
        $pass = new AttributeAutoconfigurationPass();
        $lookup = new ReflectionMethod($pass, 'findConfigurators');
        $table = [];
        $missing = 'MissingConfiguratorTestAttribute';
        $loads = 0;
        $loader = static function ($class) use ($missing, &$loads) {
            if ($class === $missing) {
                ++$loads;
            }
        };
        spl_autoload_register($loader);
        try {
            $this->assertSame([], $lookup->invokeArgs($pass, [&$table, $missing]));
            $this->assertSame([], $lookup->invokeArgs($pass, [&$table, $missing]));
        } finally {
            spl_autoload_unregister($loader);
        }
        $this->assertSame(1, $loads);
    }

    public function testRegistrationSeesLiveTagsAndCustomDefinitions()
    {
        $registration = new RegisterAutoconfigureAttributesPass();
        $service = new Definition();
        $this->assertFalse($registration->accept($service));
        $service->setAutoconfigured(true)->setAbstract(true);
        $this->assertTrue($registration->accept($service));
        $service->addTag('container.ignore_attributes');
        $this->assertFalse($registration->accept($service));
        $service->clearTag('container.ignore_attributes');
        $this->assertTrue($registration->accept($service));
        $custom = new class extends Definition {
            public array $calls = [];

            public function isAutoconfigured(): bool
            {
                $this->calls[] = 'enabled';

                return true;
            }

            public function hasTag(string $name): bool
            {
                $this->calls[] = $name;

                return false;
            }
        };
        $this->assertTrue($registration->accept($custom));
        $this->assertSame(['enabled', 'container.ignore_attributes'], $custom->calls);
    }

    public function testRecursiveWalkIncludesOnlyExcludedAbstractServices()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(ServiceHint::class, static function ($rule, $hint) {
            $rule->addTag('found');
        });
        $abstract = $container->register('abstract', TargetClient::class)->setAbstract(true)->setAutoconfigured(true);
        $excluded = $container->register('excluded', TargetClient::class)->setAbstract(true)->setAutoconfigured(true)->addTag('container.excluded');
        $ignored = $container->register('ignored', TargetClient::class)->setAutoconfigured(true)->addTag('container.ignore_attributes');
        (new AttributeAutoconfigurationPass())->process($container);

        $this->assertSame([], $abstract->getInstanceofConditionals());
        $this->assertTrue($excluded->getInstanceofConditionals()[TargetClient::class]->hasTag('found'));
        $this->assertSame([], $ignored->getInstanceofConditionals());
    }
}

#[Attribute(Attribute::TARGET_ALL)]
class ServiceHint
{
    public function __construct(public string $key)
    {
    }
}

#[Attribute(Attribute::TARGET_ALL)]
class MiddleHint extends ServiceHint
{
}

#[Attribute(Attribute::TARGET_ALL)]
final class SpecificHint extends MiddleHint
{
}

class_alias(SpecificHint::class, 'TargetHintAlias');
class_alias(SpecificHint::class, '2147483199');

#[TargetHintAlias('class')]
final class TargetClient
{
    #[ServiceHint('property')]
    public string $title;

    #[ServiceHint('static')]
    public static string $other;

    public function __construct(#[SpecificHint('constructor')] string $name)
    {
    }

    #[MiddleHint('method')]
    public function setValue(#[SpecificHint('argument')] string $value)
    {
    }
}
