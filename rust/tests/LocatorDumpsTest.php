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
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class LocatorDumpsTest extends TestCase
{
    public function testAliasesAndTypesUseDifferentNames()
    {
        [$dumper] = $this->dumper();
        $code = $this->render($dumper, ['a' => new TypedReference('alias', 'App\Item'), 'b' => new Reference('leaf')]);

        self::assertStringContainsString("'a' => ['services', 'leaf', 'getLeafService', false],", $code);
        self::assertStringContainsString("'a' => 'App\\\\Item',", $code);
        self::assertStringContainsString("'b' => '?',", $code);
        self::assertSame(['leaf' => true], $this->state($dumper)[0]);
    }

    public function testSparseAndBinaryKeysMatchTheTypeMap()
    {
        [$dumper] = $this->dumper();
        $values = [0 => true, \PHP_INT_MIN => \PHP_INT_MIN, '01' => 7, "a'\\\xff" => 'raw', -4 => false, 'last' => null];
        unset($values[0]);
        $code = $this->render($dumper, $values);

        self::assertSame(2, substr_count($code, '-9223372036854775807-1 => '));
        self::assertSame(2, substr_count($code, "'01' => "));
        self::assertSame(2, substr_count($code, var_export("a'\\\xff", true).' => '));
        self::assertStringContainsString("-4 => [false],\n            'last' => [NULL],", $code);
        self::assertSame($code, $this->render($dumper, $values));
    }

    public function testColdAndCachedExportsPreserveInsertionOrder()
    {
        [$dumper] = $this->dumper();
        $values = ['two' => new Reference('fresh'), 'one' => new TypedReference('alias', 'Item'), 4 => 'literal'];
        $first = $this->render($dumper, $values);
        $state = $this->state($dumper);
        self::assertSame(['fresh' => true, 'leaf' => true], $state[0]);
        self::assertSame(['two', 'getFreshService', '?', 'one', 'services', 'getLeafService', 'Item', 'literal'], array_keys($state[1]));
        self::assertTrue($state[2]);
        self::assertSame($first, $this->render($dumper, $values));
        self::assertSame($state, $this->state($dumper));
    }

    public function testSplitFilesHonorHotPathsAndLiveDefinitions()
    {
        [$dumper, $builder] = $this->dumper(['as_files' => true, 'hot_path_tag' => 'my.hot']);
        $argument = [new Reference('leaf'), new Reference('fresh', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE)];
        $code = $this->render($dumper, $argument);
        self::assertStringContainsString("['services', 'leaf', 'getLeafService', true]", $code);
        self::assertStringContainsString("[false, 'fresh', NULL, true]", $code);
        $leaf = $builder->getDefinition('leaf')->setPublic(false)->addTag('my.hot');
        self::assertStringContainsString("['privates', 'leaf', 'getLeafService', false]", $this->render($dumper, $argument));
        $leaf->setDeprecated('test/package', '1.0', '');
        self::assertStringContainsString("['privates', 'leaf', 'getLeafService', true]", $this->render($dumper, $argument));
    }

    public function testInlineFactoriesAndResolvedLazyProxies()
    {
        [$dumper] = $this->dumper(['as_files' => true, 'inline_factories' => true]);
        $lazy = new LazyProxyArgument($ref = new Reference('unknown'));
        $lazy->setValues([$ref, null, new TypedReference('alias', 'Resolved')]);
        $code = $this->render($dumper, [$lazy]);
        self::assertStringContainsString("['services', 'leaf', 'getLeafService', false]", $code);
        self::assertStringContainsString("0 => 'Resolved',", $code);
    }

    public function testMissingDefinitionLeavesOnlyTheEarlierRowsVisible()
    {
        [$dumper] = $this->dumper();
        try {
            $this->render($dumper, ['ok' => new Reference('leaf'), 'failure' => new Reference('missing'), 'after' => new Reference('fresh')]);
            self::fail('Expected a missing service.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('missing', $e->getId());
        }
        [$ids, $exports, $enabled] = $this->state($dumper);
        self::assertSame(['leaf' => true], $ids);
        self::assertArrayNotHasKey('failure', $exports);
        self::assertFalse($enabled);
        self::assertStringContainsString('getFreshService', $this->render($dumper, [new Reference('fresh')]));
    }

    public function testErrorClosureRunsOnceAfterEarlierReference()
    {
        [$dumper, $builder] = $this->dumper();
        $calls = [];
        $builder->getDefinition('fresh')->addError(function () use ($dumper, &$calls) {
            $calls[] = $this->state($dumper)[0];

            return 'service unavailable';
        });
        $values = [new Reference('leaf'), new Reference('fresh')];
        $code = $this->render($dumper, $values);
        self::assertStringContainsString("[false, 'fresh', NULL, 'service unavailable']", $code);
        self::assertSame($code, $this->render($dumper, $values));
        self::assertSame([['leaf' => true]], $calls);
    }

    public function testOverriddenGetterAndReferenceKeepTheirCalls()
    {
        [$dumper] = $this->dumper();
        $typed = new class('alias', 'ignored') extends TypedReference {
            public int $calls = 0;

            public function getType(): string
            {
                return 'Actual'.++$this->calls;
            }
        };
        $arg = new class([$typed]) extends ServiceLocatorArgument {
            public int $calls = 0;

            public function getValues(): array
            {
                ++$this->calls;

                return parent::getValues();
            }
        };
        $render = Closure::bind(static fn () => $dumper->dumpValue($arg), null, PhpDumper::class);
        self::assertStringContainsString("'Actual1'", $render());
        self::assertStringContainsString("'Actual2'", $render());
        self::assertSame(2, $arg->calls);
        self::assertSame(2, $typed->calls);
    }

    public function testInterpolationAndMultilineTextStillUseTheDumper()
    {
        [$dumper] = $this->dumper();
        $code = $this->render($dumper, ['number' => '%answer%', 'percent' => '100%%', 'multiline' => "a\nb"]);
        self::assertStringContainsString("'number' => [42]", $code);
        self::assertStringContainsString("'percent' => ['100%']", $code);
        self::assertStringContainsString(<<<'PHP'
            'multiline' => ['a'."\n".'b']
            PHP, $code);
    }

    public function testEmptyMapStillEnablesTheServiceGetter()
    {
        [$dumper] = $this->dumper();
        self::assertStringEndsWith(', [], [])', $this->render($dumper, []));
        self::assertSame([[], [], true], $this->state($dumper));
    }

    private function dumper(array $options = []): array
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('answer', 42);
        $builder->register('leaf', stdClass::class)->setPublic(true);
        $builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
        $builder->setAlias('alias', 'leaf')->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump($options + ['debug' => false]);

        // dump() switches back to single-file mode before it returns.
        if ($options['as_files'] ?? false) {
            new ReflectionProperty($dumper, 'asFiles')->setValue($dumper, true);
        }

        return [$dumper, $builder];
    }

    private function render(PhpDumper $dumper, array $values): string
    {
        return Closure::bind(static fn () => $dumper->dumpValue(new ServiceLocatorArgument($values)), null, PhpDumper::class)();
    }

    private function state(PhpDumper $dumper): array
    {
        return Closure::bind(static fn () => [$dumper->locatedIds, $dumper->exportedVariables, $dumper->addGetService], null, PhpDumper::class)();
    }
}
