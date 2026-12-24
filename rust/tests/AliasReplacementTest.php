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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ReplaceAliasByActualDefinitionPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class AliasReplacementTest extends TestCase
{
    public function testPriorityIsStableAcrossDuplicateTargetsAndRemovedAliases()
    {
        $builder = new ContainerBuilder();
        $service = $builder->register('private');
        $builder->setAlias('old', 'private')->setPublic(true)->setDeprecated('app/pkg', '1', 'Replace %alias_id%.');
        $builder->setAlias('hole', 'private');
        $builder->setAlias('first', 'private')->setPublic(true);
        $builder->setAlias('second', 'private');
        $builder->removeAlias('hole');
        $builder->setAlias('another', 'private')->setDeprecated('app/pkg', '2', '');

        (new ReplaceAliasByActualDefinitionPass())->process($builder);
        self::assertSame($service, $builder->getDefinition('first'));
        self::assertTrue($service->isPublic());
        self::assertFalse($service->hasTag('container.private'));
        self::assertSame('first', (string) $builder->getAlias('second'));
        self::assertSame('first', (string) $builder->getAlias('old'));
        self::assertSame('Replace old.', $builder->getAlias('old')->getDeprecation('old')['message']);
        self::assertTrue($builder->getAlias('another')->isDeprecated());
    }

    public function testWeakAndTypedOccurrencesRemainDistinctWhenRenamed()
    {
        $builder = new ContainerBuilder();
        $builder->register('01');
        $builder->setAlias('1', '01')->setPublic(true);
        $ref = new TypedReference('01', 'Type', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $other = new Reference('absent');
        $original = ['a' => $ref, -4 => $other, 5 => $ref, 'nested' => [$ref]];
        $root = $builder->register('root')->setArguments($original);
        $builder->register('skip')->addTag('container.excluded')->setArguments([$ref]);

        (new ReplaceAliasByActualDefinitionPass())->process($builder);
        $actual = $root->getArguments();
        self::assertSame(array_keys($original), array_keys($actual));
        self::assertSame($other, $actual[-4]);
        self::assertNotSame($actual['a'], $actual[5]);
        self::assertNotSame($actual[5], $actual['nested'][0]);
        foreach ([$actual['a'], $actual[5], $actual['nested'][0]] as $changed) {
            self::assertSame(Reference::class, $changed::class);
            self::assertSame('1', (string) $changed);
            self::assertSame(ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE, $changed->getInvalidBehavior());
        }
        self::assertSame($ref, $builder->getDefinition('skip')->getArgument(0));
        self::assertSame('01', (string) $ref);
        self::assertCount(3, $builder->getCompiler()->getLog());
    }

    public function testLoggingCanChangeALaterReference()
    {
        $builder = new class extends ContainerBuilder {
            public Reference $later;

            public function log(CompilerPassInterface $pass, string $message): void
            {
                parent::log($pass, $message);
                (new ReflectionProperty(Reference::class, 'id'))->setValue($this->later, 'other');
            }
        };
        $builder->register('old');
        $builder->setAlias('new', 'old');
        $builder->register('other');
        $builder->setAlias('second', 'other');
        $builder->later = new Reference('no.match');
        $root = $builder->register('root')->setArguments([new Reference('old'), 42, $builder->later]);

        (new ReplaceAliasByActualDefinitionPass())->process($builder);
        self::assertSame('new', (string) $root->getArgument(0));
        self::assertSame('second', (string) $root->getArgument(2));
        self::assertCount(2, $builder->getCompiler()->getLog());
    }

    public function testInlineDefinitionsAndTrackedCallablesFollowTheSameOrder()
    {
        $builder = new ContainerBuilder();
        $ref = new Reference('target');
        $builder->register('target');
        $builder->setAlias('replacement', 'target');
        $inline = (new Definition())->setFactory([$ref, 'make'])->setConfigurator([$ref, 'setup']);
        $root = $builder->register('root')->setArguments([new IteratorArgument([$inline])])
            ->setProperty('service', $ref)->addMethodCall('with', [$ref], true);
        $untracked = $builder->register('unchanged')->setFactory([$ref, 'make'])->setChanges([]);

        (new ReplaceAliasByActualDefinitionPass())->process($builder);
        self::assertSame('replacement', (string) $inline->getFactory()[0]);
        self::assertSame('replacement', (string) $inline->getConfigurator()[0]);
        self::assertSame('replacement', (string) $root->getProperties()['service']);
        self::assertSame('replacement', (string) $root->getMethodCalls()[0][1][0]);
        self::assertSame($ref, $untracked->getFactory()[0]);
        self::assertCount(4, $builder->getCompiler()->getLog());
    }

    public function testLastVisitedIdSurvivesAnEntirelyExcludedPass()
    {
        $pass = new ReplaceAliasByActualDefinitionPass();
        $id = new ReflectionProperty($pass, 'currentId');
        $builder = new ContainerBuilder();
        $builder->register('0');
        $builder->register('excluded')->addTag('container.excluded');

        $pass->process($builder);
        self::assertSame('0', $id->getValue($pass));
        $builder->getDefinition('service_container')->addTag('container.excluded');
        $builder->removeDefinition('0');
        $pass->process($builder);
        self::assertSame('0', $id->getValue($pass));
        self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
    }
}
