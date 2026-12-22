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
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\RemoveAbstractDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\RemovePrivateAliasesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class RemovalPassTest extends TestCase
{
    public function testMixedKeysHolesAndRemovalLog()
    {
        $builder = new ContainerBuilder();
        $builder->register('0')->setAbstract(true);
        $builder->register('old');
        $builder->removeDefinition('old');
        $builder->register('source');
        $builder->register('.internal')->setAbstract(true);
        $builder->register('-2')->setAbstract(true);
        $builder->setAlias('01', 'source');
        $builder->setAlias('public', 'source')->setPublic(true);
        $builder->setAlias('3', 'source');

        (new RemoveAbstractDefinitionsPass())->process($builder);
        (new RemovePrivateAliasesPass())->process($builder);

        self::assertSame(['service_container', 'source'], array_keys($builder->getDefinitions()));
        self::assertSame(['public'], array_keys($builder->getAliases()));
        self::assertSame(['old', 0, -2, '01', 3], array_keys($builder->getRemovedIds()));
        self::assertSame([
            RemoveAbstractDefinitionsPass::class.': Removed service "0"; reason: abstract.',
            RemoveAbstractDefinitionsPass::class.': Removed service ".internal"; reason: abstract.',
            RemoveAbstractDefinitionsPass::class.': Removed service "-2"; reason: abstract.',
            RemovePrivateAliasesPass::class.': Removed service "01"; reason: private alias.',
            RemovePrivateAliasesPass::class.': Removed service "3"; reason: private alias.',
        ], $builder->getCompiler()->getLog());
    }

    public function testEnvironmentCountsIncludeKeysAndNestedDefinitions()
    {
        $builder = new ContainerBuilder();
        $placeholder = $builder->getParameterBag()->get('env(PRODUCT_NAME)');
        $builder->register('first')->setAbstract(true);
        $builder->register('key')->setAbstract(true)->addArgument([$placeholder => 'value']);
        $builder->register('nested')->setAbstract(true)->setProperty('model', new Definition(null, [$placeholder]));
        $builder->register('value')->setAbstract(true)->addTag('item', ['name' => 'partial '.$placeholder]);
        $builder->register('kept')->addArgument($placeholder);

        (new RemoveAbstractDefinitionsPass())->process($builder);

        self::assertSame(['PRODUCT_NAME' => 3], $builder->getEnvCounters());
        self::assertSame(['first', 'key', 'nested', 'value'], array_keys($builder->getRemovedIds()));
    }

    public function testLiveAbstractReaderChangesLaterFlagAndAddsANewService()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->setAbstract(true);
        $builder->setDefinition('custom', $custom = new class($builder) extends Definition {
            public int $calls = 0;

            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct();
            }

            public function isAbstract(): bool
            {
                ++$this->calls;
                $this->builder->getDefinition('later')->setAbstract(true);
                $this->builder->register('new')->setAbstract(true);

                return false;
            }
        });
        $builder->register('later');

        (new RemoveAbstractDefinitionsPass())->process($builder);

        self::assertSame(1, $custom->calls);
        self::assertSame(['first', 'later'], array_keys($builder->getRemovedIds()));
        self::assertTrue($builder->hasDefinition('new'));
    }

    public function testLiveAliasReaderChangesLaterVisibility()
    {
        $builder = new ContainerBuilder();
        $builder->setAlias('first', 'source');
        $builder->setAlias('custom', $custom = new class($builder) extends Alias {
            public int $calls = 0;

            public function __construct(private ContainerBuilder $builder)
            {
                parent::__construct('source');
            }

            public function isPublic(): bool
            {
                ++$this->calls;
                $this->builder->getAlias('later')->setPublic(true);
                $this->builder->setAlias('extra', 'source');

                return false;
            }
        });
        $builder->setAlias('later', 'source');

        (new RemovePrivateAliasesPass())->process($builder);

        self::assertSame(1, $custom->calls);
        self::assertSame(['later', 'extra'], array_keys($builder->getAliases()));
        self::assertSame(['first', 'custom'], array_keys($builder->getRemovedIds()));
    }

    public function testBuilderCallbackSeesResolutionBeforeRemovalAndLoggingAfterwards()
    {
        $builder = new class extends ContainerBuilder {
            public array $events = [];

            public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
            {
                if ($value instanceof Definition) {
                    $this->events[] = ['resolve', $this->hasDefinition('base')];
                }

                return parent::resolveEnvPlaceholders($value, $format, $usedEnvs);
            }

            public function log(CompilerPassInterface $pass, string $message): void
            {
                $this->events[] = [$pass::class, array_keys($this->getRemovedIds())];
                parent::log($pass, $message);
            }
        };
        $builder->register('base')->setAbstract(true);
        $builder->setAlias('private', 'target');

        (new RemoveAbstractDefinitionsPass())->process($builder);
        (new RemovePrivateAliasesPass())->process($builder);

        self::assertSame([
            ['resolve', true],
            [RemoveAbstractDefinitionsPass::class, ['base']],
            [RemovePrivateAliasesPass::class, ['base', 'private']],
        ], $builder->events);
    }

    public function testAliasLogStillResolvesEnvironmentMarkers()
    {
        $builder = new ContainerBuilder();
        $placeholder = $builder->getParameterBag()->get('env(CATALOG)');
        $builder->setAlias('plain', 'source');
        $builder->setAlias('item_'.$placeholder, 'source');
        $builder->setAlias('end', 'source');

        (new RemovePrivateAliasesPass())->process($builder);

        self::assertSame(['CATALOG' => 1], $builder->getEnvCounters());
        self::assertSame(RemovePrivateAliasesPass::class.': Removed service "item_%env(CATALOG)%"; reason: private alias.', $builder->getCompiler()->getLog()[1]);
        self::assertSame(['plain', 'item_'.$placeholder, 'end'], array_keys($builder->getRemovedIds()));
    }

    public function testLazyReadersRunOnlyWhenTheirTurnArrives()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->setAbstract(true);
        $builder->setAlias('private', 'source');
        $events = [];
        $definition = (new ReflectionClass(Definition::class))->newLazyGhost(static function (Definition $value) use (&$events, $builder) {
            $events[] = ['definition', $builder->hasDefinition('first')];
            $value->setAbstract(true);
        });
        $builder->setDefinition('later', $definition);
        $alias = $builder->setAlias('public', 'source');
        (new ReflectionClass(Alias::class))->resetAsLazyGhost($alias, static function (Alias $value) use (&$events, $builder) {
            $events[] = ['alias', $builder->hasAlias('private')];
            $value->__construct('source', true);
        });
        (new RemoveAbstractDefinitionsPass())->process($builder);
        (new RemovePrivateAliasesPass())->process($builder);

        self::assertSame([['definition', false], ['alias', false]], $events);
        self::assertFalse($builder->hasDefinition('later'));
        self::assertTrue($builder->hasAlias('public'));
    }

    public function testResumeAfterReaderThrows()
    {
        $builder = new ContainerBuilder();
        $builder->register('first')->setAbstract(true);
        $builder->setDefinition('bad', new class extends Definition {
            public function isAbstract(): bool
            {
                throw new LogicException('custom reader');
            }
        });
        $builder->register('last')->setAbstract(true);

        $pass = new RemoveAbstractDefinitionsPass();
        try {
            $pass->process($builder);
            self::fail('The custom flag reader must run.');
        } catch (LogicException $e) {
            self::assertSame('custom reader', $e->getMessage());
        }
        self::assertSame(['first'], array_keys($builder->getRemovedIds()));
        $builder->removeDefinition('bad');
        $pass->process($builder);
        self::assertSame(['first', 'bad', 'last'], array_keys($builder->getRemovedIds()));
    }
}
