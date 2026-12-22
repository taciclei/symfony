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
use Symfony\Component\DependencyInjection\Attribute\AsCallable;
use Symfony\Component\DependencyInjection\Compiler\RegisterAsCallableAttributesPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterCallableServicesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

final class CallableServicesTest extends TestCase
{
    public function testDirectMethodsPreserveCaseAndEachServiceGetsItsOwnReference()
    {
        $builder = new ContainerBuilder();
        $a = $builder->register('a', CallableEndpoints::class)->setAutoconfigured(true);
        $b = $builder->register('b', CallableEndpoints::class)->setAutoconfigured(true);
        (new RegisterAsCallableAttributesPass())->process($builder);
        $tags = [
            ['method' => 'sendMail', 'declared_by' => CallableEndpoints::class],
            ['method' => 'exportCSV', 'declared_by' => CallableEndpoints::class],
        ];
        self::assertSame($tags, $a->getTag(RegisterCallableServicesPass::TAG));
        self::assertSame($tags, $b->getTag(RegisterCallableServicesPass::TAG));
        (new RegisterCallableServicesPass())->process($builder);

        self::assertFalse($a->hasTag(RegisterCallableServicesPass::TAG));
        self::assertFalse($b->hasTag(RegisterCallableServicesPass::TAG));
        foreach (['a', 'b'] as $id) {
            $mail = $builder->getDefinition($id.'::sendMail');
            $csv = $builder->getDefinition($id.'::exportCSV');
            self::assertTrue($mail->isLazy());
            self::assertEquals([new Reference($id), 'sendMail'], $mail->getArgument(0));
            self::assertSame([['flags' => ['empty' => '', 'zero' => '0', 'null' => null]]], $mail->getTag('notify'));
            self::assertFalse($csv->isLazy());
            self::assertSame([CallableEndpoints::class, 'exportCSV'], $csv->getArgument(0));
        }
    }

    public function testDirectDeclarationsPrecedeRulesAndRetainTheirFirstPosition()
    {
        $builder = new ContainerBuilder();
        $builder->register('mail', CallableEndpoints::class)
            ->addTag(RegisterCallableServicesPass::TAG, ['method' => 'sendMail', 'declared_by' => CallableRuleOne::class, 'inherited' => true])
            ->addTag(RegisterCallableServicesPass::TAG, ['method' => 'exportCSV', 'declared_by' => CallableEndpoints::class])
            ->addTag(RegisterCallableServicesPass::TAG, ['method' => 'sendMail', 'declared_by' => CallableRuleTwo::class])
            ->addTag(RegisterCallableServicesPass::TAG, ['method' => 'sendMail', 'declared_by' => CallableEndpoints::class]);
        $builder->register('rule', CallableEndpoints::class)
            ->addTag(RegisterCallableServicesPass::TAG, ['method' => 'sendMail', 'declared_by' => CallableRuleOne::class, 'inherited' => true])
            ->addTag(RegisterCallableServicesPass::TAG, ['method' => 'sendMail', 'declared_by' => CallableRuleTwo::class, 'inherited' => true]);

        (new RegisterCallableServicesPass())->process($builder);
        self::assertSame(['mail::exportCSV', 'mail::sendMail', 'rule::sendMail'], array_slice(array_keys($builder->getDefinitions()), -3));
        self::assertTrue($builder->getDefinition('mail::sendMail')->hasTag('notify'));
        self::assertSame(['first' => [[]]], $builder->getDefinition('rule::sendMail')->getTags());
    }

    public function testEarlierTagCanEnableTheNextServiceAndMakeItsOwnDefinitionAbstract()
    {
        $builder = new ContainerBuilder();
        $first = new class(CallableEndpoints::class) extends Definition {
            public Definition $next;

            public function addTag(string $name, array $attributes = []): static
            {
                $this->next->setAutoconfigured(true);
                $this->setAbstract(true);

                return parent::addTag($name, $attributes);
            }
        };
        $builder->setDefinition('first', $first)->setAutoconfigured(true);
        $next = $first->next = $builder->register('next', CallableEndpoints::class);
        $ignored = $builder->register('ignored', CallableEndpoints::class)->setAutoconfigured(true)->addTag('container.ignore_attributes');
        (new RegisterAsCallableAttributesPass())->process($builder);

        self::assertCount(1, $first->getTag(RegisterCallableServicesPass::TAG));
        self::assertCount(2, $next->getTag(RegisterCallableServicesPass::TAG));
        self::assertFalse($ignored->hasTag(RegisterCallableServicesPass::TAG));
    }

    public function testRulesReachAbstractResourcesAndOverridesDropAttributes()
    {
        $builder = new ContainerBuilder();
        $interface = $builder->register('rule', CallableRuleOne::class)->setAutoconfigured(true)->setAbstract(true)->addTag('container.excluded');
        $child = $builder->register('child', CallableOverride::class)->setAutoconfigured(true);
        (new RegisterAsCallableAttributesPass())->process($builder);

        self::assertFalse($interface->hasTag(RegisterCallableServicesPass::TAG));
        self::assertSame([['method' => 'sendMail', 'declared_by' => CallableRuleOne::class, 'inherited' => true]], $builder->getAutoconfiguredInstanceof()[CallableRuleOne::class]->getTag(RegisterCallableServicesPass::TAG));
        self::assertSame([['method' => 'exportCSV', 'declared_by' => CallableEndpoints::class]], $child->getTag(RegisterCallableServicesPass::TAG));
    }

    public function testCustomReflectorCanHideMethodsBetweenTwoOrdinaryServices()
    {
        $builder = new class extends ContainerBuilder {
            public int $lookups = 0;

            public function getReflectionClass(?string $class, bool $throw = true): ?ReflectionClass
            {
                if (2 === ++$this->lookups) {
                    return new class($class) extends ReflectionClass {
                        public function getMethods(?int $filter = null): array
                        {
                            return [$this->getMethod('sendMail')];
                        }
                    };
                }

                return parent::getReflectionClass($class, $throw);
            }
        };
        foreach (['a', 'b', 'c'] as $id) {
            $builder->register($id, CallableEndpoints::class)->setAutoconfigured(true);
        }
        (new RegisterAsCallableAttributesPass())->process($builder);
        self::assertSame(3, $builder->lookups);
        self::assertCount(2, $builder->getDefinition('a')->getTag(RegisterCallableServicesPass::TAG));
        self::assertCount(1, $builder->getDefinition('b')->getTag(RegisterCallableServicesPass::TAG));
        self::assertCount(2, $builder->getDefinition('c')->getTag(RegisterCallableServicesPass::TAG));
    }

    public function testBadVisibilityPreservesTheEarlierTag()
    {
        $builder = new ContainerBuilder();
        $source = $builder->register('bad', CallableVisibility::class)->setAutoconfigured(true);
        try {
            (new RegisterAsCallableAttributesPass())->process($builder);
            self::fail('Expected a visibility error.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('CallableVisibility::hidden()', $e->getMessage());
        }
        self::assertSame([['method' => 'ok', 'declared_by' => CallableVisibility::class]], $source->getTag(RegisterCallableServicesPass::TAG));
    }

    public function testNestedTagErrorLeavesARegisteredClosureAndReportsTheWholePath()
    {
        $builder = new ContainerBuilder();
        $source = $builder->register('bad', CallableBadTag::class)->setAutoconfigured(true);
        (new RegisterAsCallableAttributesPass())->process($builder);
        try {
            (new RegisterCallableServicesPass())->process($builder);
            self::fail('Expected a nested tag error.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('"metadata.0.handler"', $e->getMessage());
            self::assertStringContainsString('stdClass', $e->getMessage());
        }
        self::assertFalse($source->hasTag(RegisterCallableServicesPass::TAG));
        self::assertSame(['earlier' => [[]]], $builder->getDefinition('bad::run')->getTags());
    }

    public function testAttributeSubclassesConstructFreshInstancesDuringRegistration()
    {
        CallableSequence::$count = 0;
        $builder = new ContainerBuilder();
        $builder->register('one', CallableWithSequence::class)->setAutoconfigured(true);
        $builder->register('two', CallableWithSequence::class)->setAutoconfigured(true);
        (new RegisterAsCallableAttributesPass())->process($builder);
        self::assertSame(0, CallableSequence::$count);
        (new RegisterCallableServicesPass())->process($builder);
        self::assertSame(2, CallableSequence::$count);
        self::assertTrue($builder->getDefinition('one::run')->hasTag('sequence.1'));
        self::assertTrue($builder->getDefinition('two::run')->hasTag('sequence.2'));
    }
}

class CallableEndpoints
{
    #[AsCallable([['notify' => ['flags' => ['empty' => '', 'zero' => '0', 'null' => null]]]])]
    public function sendMail()
    {
    }

    #[AsCallable]
    public static function exportCSV()
    {
    }

    public function ignored(#[AsCallable] string $input)
    {
    }
}

final class CallableOverride extends CallableEndpoints
{
    public function sendMail()
    {
    }
}

interface CallableRuleOne
{
    #[AsCallable(['first'])]
    public function sendMail();
}

interface CallableRuleTwo
{
    #[AsCallable(['second'])]
    public function sendMail();
}

final class CallableVisibility
{
    #[AsCallable]
    public function __construct()
    {
    }

    #[AsCallable]
    public function ok()
    {
    }

    #[AsCallable]
    private function hidden()
    {
    }
}

final class CallableBadTag
{
    #[AsCallable(['earlier', ['invalid' => ['metadata' => [['handler' => new stdClass()]]]]])]
    public function run()
    {
    }
}

#[Attribute(Attribute::TARGET_METHOD)]
final class CallableSequence extends AsCallable
{
    public static int $count = 0;

    public function __construct()
    {
        parent::__construct(['sequence.'.++self::$count]);
    }
}

final class CallableWithSequence
{
    #[CallableSequence]
    public function run()
    {
    }
}
