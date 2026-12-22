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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class InlineVariablesTest extends TestCase
{
    public function testSingleUseAndNonSharedServicesNeedNoLocal()
    {
        $emit = $this->emitter(['catalog' => [1, 1, true], 'fresh' => [4, 1, true], 'service_container' => [2, 1, true]]);
        $fresh = new Reference('fresh');
        self::assertSame('', $emit([[], ['nested' => [new TypedReference('store', 'Catalog'), $fresh]], $fresh, new Reference('service_container')]));
        self::assertSame('', $emit([null, 3.2, true, ['key' => ['string', 0]]]));
    }

    public function testNestedAliasesUseOneVariablePerResolvedService()
    {
        $emit = $this->emitter(['catalog' => [3, 1, true], 'item' => [2, 1, false]]);
        $catalog = new Reference('store');
        $item = new Reference('item');
        $code = $emit([[['first' => $item]], [$catalog, $item], new Reference('catalog'), $catalog]);
        self::assertSame("        \$a = (\$container->services['item'] ??= new \\stdClass());\n        \$b = (\$container->services['catalog'] ??= new \\stdClass());\n", $code);
        self::assertSame('', $emit([$catalog, $item], false));
    }

    public function testMissingOptionalServiceKeepsItsInvalidBehavior()
    {
        $emit = $this->emitter(['missing' => [2, 3, false]]);
        self::assertSame("        \$a = (\$container->services['missing'] ?? \$container->get('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE));\n", $emit([[new Reference('missing')]], false));
    }

    public function testNumericAndPaddedKeysRemainDistinct()
    {
        $emit = $this->emitter([0 => [1, 1, true], '00' => [2, 1, true]]);
        self::assertSame("        \$a = (\$container->services['00'] ?? \$container->get('00'));\n", $emit([new Reference('0'), [new Reference('00')]]));
    }

    public function testLiveGetterCanChangeLaterSharing()
    {
        $emit = $this->emitter(['catalog' => [1, 1, true], 'fresh' => [2, 1, true]], $builder);
        $field = new ReflectionProperty($builder, 'definitions');
        $definitions = $field->getValue($builder);
        $first = new class($definitions['fresh']) extends Definition {
            public int $reads = 0;

            public function __construct(private Definition $other)
            {
                parent::__construct(stdClass::class);
            }

            public function isShared(): bool
            {
                ++$this->reads;
                $this->other->setShared(true);

                return false;
            }
        };
        $definitions['catalog'] = $first;
        $field->setValue($builder, $definitions);
        self::assertSame("        \$a = (\$container->services['fresh'] ??= new \\stdClass());\n", $emit([new Reference('store'), [new Reference('fresh')]]));
        self::assertSame(1, $first->reads);
    }

    public function testReferenceConversionCanReplaceTheNextArgument()
    {
        $emit = $this->emitter(['catalog' => [1, 1, true], 'item' => [2, 1, true]]);
        $next = new Reference('catalog');
        $first = new class($next) extends Reference {
            public int $reads = 0;

            public function __construct(private Reference &$next)
            {
                parent::__construct('catalog');
            }

            public function __toString(): string
            {
                ++$this->reads;
                $this->next = new Reference('item');

                return parent::__toString();
            }
        };
        self::assertStringContainsString("services['item']", $emit([[$first], [&$next]]));
        self::assertSame(1, $first->reads);
    }

    public function testExceptionsPreservePreviouslyGeneratedVariables()
    {
        $emit = $this->emitter(['item' => [2, 1, true], 'catalog' => [2, 1, true]]);
        $broken = new class('item') extends Reference {
            public function __toString(): string
            {
                throw new LogicException('stop');
            }
        };
        try {
            $emit([[new Reference('item')], [$broken], new Reference('catalog')]);
            self::fail('Missing exception.');
        } catch (LogicException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        self::assertSame('', $emit([new Reference('item')]));
        self::assertStringStartsWith('        $b = ', $emit([new Reference('catalog')]));
    }

    public function testDeepAndSparseArrays()
    {
        $emit = $this->emitter(['item' => [2, 1, true]]);
        $arguments = [null, false, new Reference('item')];
        unset($arguments[1]);
        for ($i = 0; $i < 50; ++$i) {
            $arguments = [$arguments];
        }
        self::assertStringContainsString("services['item']", $emit($arguments));
    }

    private function emitter(array $calls, ?ContainerBuilder &$builder = null): Closure
    {
        $builder = new ContainerBuilder();
        foreach (['main', 'item', 'catalog', 'fresh'] as $id) {
            $builder->register($id, stdClass::class)->setPublic(true)->setShared('fresh' !== $id);
        }
        $builder->compile();
        $builder->setAlias('store', 'shop');
        $builder->setAlias('shop', 'catalog');
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);
        foreach (['serviceCalls' => $calls, 'referenceVariables' => [], 'variableCount' => 0] as $field => $value) {
            (new ReflectionProperty($dumper, $field))->setValue($dumper, $value);
        }
        $emit = (new ReflectionMethod($dumper, 'addInlineVariables'))->getClosure($dumper);
        $root = $builder->getDefinition('main');

        return static fn (array $arguments, bool $constructor = true) => $emit('main', $root, $arguments, $constructor);
    }
}
