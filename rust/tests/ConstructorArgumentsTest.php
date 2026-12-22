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
use Symfony\Component\DependencyInjection\Variable;

final class ConstructorArgumentsTest extends TestCase
{
    public function testNamedArgumentsPreserveOrderAndPhpIntegerSyntax()
    {
        $emit = $this->emitter();
        $arguments = [42 => true, -4 => null, 'price' => \PHP_INT_MIN, 'visible' => false];
        self::assertSame('new \Page(true, NULL, price: '.var_export(\PHP_INT_MIN, true).', visible: false)', $emit(new Definition('Page', $arguments)));
        self::assertSame("new \\Page(42, 00: 'book', \xffname: 'yes')", $emit(new Definition('Page', [0 => 42, '00' => 'book', "\xffname" => 'yes'])));
    }

    public function testFloatFormattingTracksTheCurrentPrecision()
    {
        $emit = $this->emitter();
        $original = ini_get('serialize_precision');
        try {
            $values = [0.0, -0.0, 1.23456789, 1.0E+50, \NAN, \INF, -\INF];
            foreach ([3, -1, 17] as $precision) {
                ini_set('serialize_precision', (string) $precision);
                $code = implode(', ', array_map(static fn ($value) => var_export($value, true), $values));
                self::assertSame("new \\Page($code)", $emit(new Definition('Page', $values)));
            }
        } finally {
            ini_set('serialize_precision', $original);
        }
    }

    public function testNestedArraysKeepKeysAndUseTheParameterBag()
    {
        $emit = $this->emitter($dumper);
        $definition = new Definition('Page', [['item' => ['book', true], 7 => [0, 4]], [3, 2, 1]]);
        $expected = "new \\Page(['item' => ['book', true], 7 => [0, 4]], \$container->parameters['sizes'])";
        self::assertSame($expected, $emit($definition));
        self::assertSame($expected, $emit($definition));
        $definition->setArguments([['item' => ['book', true], 7 => [0, 4]]]);
        self::assertSame("new \\Page(['item' => ['book', true], 7 => [0, 4]])", $emit($definition));
    }

    public function testInterpolationAndReusedTextRemainDistinct()
    {
        $emit = $this->emitter();
        $def = new Definition('Page', ["book'\xff", '%color%', '%%', "a\nb"]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("new \\Page('book\\'\xff', 'blue', '%', 'a'.\"\\n\".'b')", $emit($def));
        }
    }

    public function testAliasCanChangeBetweenCalls()
    {
        $emit = $this->emitter($dumper, $builder);
        $def = new Definition('Page', [new Reference('shop'), new Reference('main'), new Reference('missing', 4)]);
        $expected = "new \\Page((\$container->services['catalog'] ??= new \\stdClass()), (\$container->services['main'] ?? \$container->get('main', 1)), null)";
        self::assertSame($expected, $emit($def));
        self::assertSame($expected, $emit($def));
        $builder->setAlias('shop', 'page');
        self::assertStringContainsString("services['page'] ?? self::getPageService", $emit($def));
        (new ReflectionProperty($dumper, 'referenceVariables'))->setValue($dumper, ['page' => new Variable('item')]);
        self::assertStringStartsWith('new \Page($item, ', $emit($def));
    }

    public function testFactoryKeepsTheLastArgumentAndMethodCallsKeepTheirNames()
    {
        $emit = $this->emitter($dumper);
        $def = (new Definition('Page', [[123]]))->setFactory('current');
        self::assertSame('123', $emit($def));
        self::assertSame('123', $emit($def));
        $def->setFactory(['Cart', 'create'])->setArguments([1, 'enabled' => true])->addMethodCall('set', ['quantity' => 3, 'active' => false]);
        self::assertSame('\Cart::create(1, enabled: true)', $emit($def));
        $calls = (new ReflectionMethod($dumper, 'addServiceMethodCalls'))->getClosure($dumper);
        self::assertSame("        \$cart->set(quantity: 3, active: false);\n", $calls($def, 'cart', null));
    }

    public function testGetterCanChangeTheNextArgument()
    {
        $emit = $this->emitter();
        $next = 7;
        $reference = new class($next) extends Reference {
            public function __construct(private int &$next)
            {
                parent::__construct('service_container');
            }

            public function __toString(): string
            {
                ++$this->next;

                return parent::__toString();
            }
        };
        $def = new Definition('Page', [$reference, &$next]);
        self::assertSame('new \Page($container, 8)', $emit($def));
        self::assertSame('new \Page($container, 9)', $emit($def));
    }

    public function testExceptionKeepsOnlyEarlierExports()
    {
        $emit = $this->emitter($dumper);
        $stop = new class('shop') extends Reference {
            public function __toString(): string
            {
                throw new LogicException('stop');
            }
        };
        try {
            $emit(new Definition('Page', ['before', $stop, 'after']));
            self::fail('Expected conversion to stop.');
        } catch (LogicException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        $cache = (new ReflectionProperty($dumper, 'exportedVariables'))->getValue($dumper);
        self::assertSame(['before' => "'before'"], $cache);
    }

    private function emitter(?PhpDumper &$dumper = null, ?ContainerBuilder &$builder = null): Closure
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('color', 'blue');
        $builder->setParameter('sizes', [3, 2, 1]);
        $builder->register('catalog', stdClass::class)->setPublic(true);
        $builder->register('main', stdClass::class)->setPublic(true)->setSynthetic(true);
        $builder->register('page', stdClass::class)->setPublic(true)->setProperty('value', 1);
        $builder->compile();
        $builder->setAlias('shop', 'catalog');
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
    }
}
