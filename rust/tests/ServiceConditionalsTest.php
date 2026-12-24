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

final class ServiceConditionalsTest extends TestCase
{
    public function testInitializationPrecedesAvailabilityAndEachGroupKeepsFirstOccurrence()
    {
        $emit = $this->emitter();
        $catalog = new Reference('catalog', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);
        $stock = new Reference('stock', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $args = [$catalog, ['shop' => [$stock, $stock, $catalog]], new TypedReference('catalog', 'Catalog', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE), new Reference('sale', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("isset(\$container->privates['stock']) && isset(\$container->services['catalog']) && \$container->has('catalog') && \$container->has('sale')", $emit($args));
        }
    }

    public function testAliasIsCheckedUnderItsDeclaredName()
    {
        $emit = $this->emitter();
        self::assertSame("\$container->has('shop')", $emit(new Reference('shop', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)));
        self::assertSame('false', $emit(new Reference('shop', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)));
        self::assertSame('false', $emit([new Reference('catalog', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), [new Reference('missing', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)]]));
    }

    public function testPrivateDefinitionsDoNotNeedAvailabilityChecks()
    {
        $emit = $this->emitter();
        self::assertSame('', $emit([new Reference('stock', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)]));
        self::assertSame('', $emit([[], null, true, 1, 'stock', new Reference('catalog'), new Reference('missing', ContainerBuilder::NULL_ON_INVALID_REFERENCE)]));
        self::assertSame('', $emit([]));
    }

    public function testIdentifierBytesAndNumericKeysStayDistinct()
    {
        $emit = $this->emitter();
        $args = array_map(static fn (string $id) => new Reference($id, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), ['5', '05', '5', "b'ook", 'a\b']);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("\$container->has('5') && \$container->has('05') && \$container->has('b\\'ook') && \$container->has('a\\\\b')", $emit($args));
        }
    }

    public function testExistingDefinitionsCanChangeVisibility()
    {
        $catalog = new Definition(stdClass::class);
        $emit = $this->emitter($catalog);
        $args = [new Reference('catalog', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), new Reference('catalog', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)];
        self::assertSame("isset(\$container->services['catalog']) && \$container->has('catalog')", $emit($args));
        $catalog->setPublic(false);
        self::assertSame("isset(\$container->privates['catalog'])", $emit($args));
        $catalog->setPublic(true);
        self::assertSame("isset(\$container->services['catalog']) && \$container->has('catalog')", $emit($args));
    }

    public function testWrapperPreservesBlankAndZeroLines()
    {
        $emit = $this->emitter(null, 'wrapServiceConditionals');
        $args = [new Reference('absent', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)];
        $code = "        yield 2;\n\n0\n        yield 3;\n";
        self::assertSame($code, $emit([], $code));
        self::assertSame("        if (\$container->has('absent')) {\n            yield 2;\n\n0\n            yield 3;\n        }\n", $emit($args, $code));
    }

    public function testCustomReferenceKeepsBothReadsAndShortCircuit()
    {
        $emit = $this->emitter();
        $custom = new class('catalog') extends Reference {
            public int $reads = 0;

            public function getInvalidBehavior(): int
            {
                return 1 === ++$this->reads ? ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE : ContainerBuilder::IGNORE_ON_INVALID_REFERENCE;
            }
        };
        self::assertSame("isset(\$container->services['catalog']) && \$container->has('catalog')", $emit([$custom]));
        self::assertSame(2, $custom->reads);
        self::assertSame('false', $emit([$custom, new Reference('absent', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)]));
        self::assertSame(3, $custom->reads);
    }

    public function testManyUniqueConditionsAndNestedValues()
    {
        $emit = $this->emitter();
        $args = $expected = [];
        for ($i = 0; $i < 70; ++$i) {
            $args[] = new Reference('site.'.$i, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);
            $expected[] = "\$container->has('site.{$i}')";
        }
        self::assertSame(implode(' && ', $expected), $emit($args));
        $value = $args[0];
        for ($i = 0; $i < 34; ++$i) {
            $value = [$value];
        }
        self::assertSame($expected[0], $emit($value));
    }

    private function emitter(?Definition $catalog = null, string $method = 'getServiceConditionals'): Closure
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $definitions = new ReflectionProperty($builder, 'definitions');
        $definitions->setValue($builder, $definitions->getValue($builder) + [
            'catalog' => ($catalog ?? new Definition(stdClass::class))->setPublic(true),
            'stock' => new Definition(stdClass::class),
        ]);
        $builder->setAlias('shop', 'catalog');
        $dumper = new PhpDumper($builder);

        return (new ReflectionMethod($dumper, $method))->getClosure($dumper);
    }
}
