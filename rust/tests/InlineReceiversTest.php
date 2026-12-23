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
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

final class InlineReceiversTest extends TestCase
{
    public function testNestedCallsReadTheCurrentArgumentsAndFactory()
    {
        [$emit] = self::fixture();
        $shop = new Definition('App\Shop');
        $cart = (new Definition('App\Cart'))->setFactory([$shop, 'cart']);
        $price = (new Definition('int'))->setFactory([$cart, 'price']);
        for ($i = 0; $i < 5; ++$i) {
            $shop->setArguments(['stock' => [$i, null, false], 'catalog' => new Reference('service_container')]);
            $cart->setArguments(['sku' => "Item'$i"]);
            $price->setArguments([$i]);
            $call = "(new \\App\\Shop(stock: [$i, NULL, false], catalog: \$container))->cart(sku: 'Item\\'$i')";
            self::assertSame($call, $emit($cart));
            self::assertSame("return (([$call, 'price']($i)));\n", $emit($price, 'return (('));
        }

        $shop->setArguments([])->setFactory(['App\Store', 'create']);
        self::assertSame("[\\App\\Store::create(), 'cart'](sku: 'Item\\'4')", $emit($cart));
        $shop->setFactory('app_shop');
        self::assertSame("[\\app_shop(), 'cart'](sku: 'Item\\'4')", $emit($cart));
        $shop->setFactory(null);
        self::assertSame("(new \\App\\Shop())->cart(sku: 'Item\\'4')", $emit($cart));
    }

    public function testMappingAndResetAreRecheckedOnEveryCall()
    {
        [$emit, $locals] = self::fixture();
        $shop = new Definition('App\Shop');
        $factory = (new Definition())->setFactory([$shop, 'cart']);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('(new \App\Shop())->cart()', $emit($factory));
            $locals[$shop] = new Variable('existing'.$i);
            self::assertSame("\$existing{$i}->cart()", $emit($factory));
            $locals[$shop] = null;
            self::assertSame('NULL->cart()', $emit($factory));
            unset($locals[$shop]);
            $shop->addTag('container.tracked_for_reset', ['method' => 'close']);
            self::assertSame("[\$container->trackForReset(new \\App\\Shop(), ['close']), 'cart']()", $emit($factory));
            $shop->clearTag('container.tracked_for_reset');
        }
    }

    public function testReceiverWithAReferencedValueStaysLive()
    {
        [$emit] = self::fixture();
        $number = 1;
        $shop = new Definition('App\Shop', [&$number]);
        $factory = (new Definition())->setFactory([$shop, 'read']);
        foreach ([1, -3, 0, 12] as $number) {
            self::assertSame("(new \\App\\Shop($number))->read()", $emit($factory));
        }
        $weak = WeakReference::create($shop);
        unset($shop, $factory);
        self::assertNull($weak->get());
    }

    public function testStorageSubclassAndDefinitionCallbacksKeepTheirOrder()
    {
        $storage = new class extends SplObjectStorage {
            public array $events = [];

            public function offsetExists(mixed $object): bool
            {
                $this->events[] = 'lookup';

                return false;
            }
        };
        [$emit] = self::fixture($storage);
        $shop = new class('App\Shop') extends Definition {
            public array $events;

            public function getArguments(): array
            {
                $this->events[] = 'arguments';

                return [count($this->events)];
            }
        };
        $shop->events = &$storage->events;
        $factory = (new Definition())->setFactory([$shop, 'read']);
        for ($i = 0; $i < 3; ++$i) {
            $storage->events = [];
            self::assertSame('(new \App\Shop(3))->read()', $emit($factory));
            self::assertSame(['lookup', 'lookup', 'arguments'], $storage->events);
        }
    }

    public function testARejectedReceiverCanBeReplacedAfterFailure()
    {
        [$emit] = self::fixture();
        $shop = new Definition('App\Shop');
        $factory = (new Definition())->setFactory([$shop, 'cart']);
        $valid = '(new \App\Shop())->cart()';
        self::assertSame($valid, $emit($factory));
        $rejected = [
            'method calls' => (clone $shop)->addMethodCall('load'),
            'properties' => (clone $shop)->setProperty('stock', 1),
            'a configurator' => (clone $shop)->setConfigurator('initialize'),
        ];
        foreach ($rejected as $what => $definition) {
            $factory->setFactory([$definition, 'cart']);
            try {
                $emit($factory);
                self::fail('Expected an invalid inline receiver.');
            } catch (RuntimeException $e) {
                self::assertSame('Cannot dump definitions which have '.$what.'.', $e->getMessage());
            }
            self::assertSame($valid, $emit($factory->setFactory([$shop, 'cart'])));
        }
        $shop->addError('out of stock');
        self::assertSame("[throw new RuntimeException('out of stock'), 'cart']()", $emit($factory));
    }

    public function testPrivateFactoriesConstructIndependentServicesInTheDumpedContainer()
    {
        $builder = new ContainerBuilder();
        for ($i = 0; $i < 8; ++$i) {
            $builder->register('shop.'.$i, ArrayObject::class)->setArguments([['stock' => $i]]);
            $builder->register('cart.'.$i, ArrayIterator::class)
                ->setFactory([new Reference('shop.'.$i), 'getIterator'])
                ->setPublic(true);
        }
        $builder->compile();
        $code = (new PhpDumper($builder))->dump(['class' => 'InlineReceiversCartContainer', 'build_time' => 1]);
        self::assertSame(8, substr_count($code, '))->getIterator()'));
        eval(substr($code, 5));
        $container = new InlineReceiversCartContainer();
        for ($i = 0; $i < 8; ++$i) {
            self::assertSame($i, $container->get('cart.'.$i)['stock']);
        }
    }

    public function testParametersFollowTheCurrentBagAndDynamicFlags()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('price', 17);
        $builder->setParameter('label', "Shop's");
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1]);
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, new SplObjectStorage());
        $dynamic = new ReflectionProperty($dumper, 'dynamicParameters');
        $emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
        $shop = new Definition('App\Shop', [new Parameter('price')]);
        $factory = (new Definition(null, [new Parameter('label')]))->setFactory([$shop, 'cart']);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame("(new \\App\\Shop(17))->cart('Shop\\'s')", $emit($factory));
            $dynamic->setValue($dumper, ['price' => true]);
            self::assertSame("(new \\App\\Shop(\$container->getParameter('price')))->cart('Shop\\'s')", $emit($factory));
            $dynamic->setValue($dumper, []);
        }
        $name = new class('price') extends Parameter {
            public int $calls = 0;

            public function __toString(): string
            {
                return ++$this->calls % 2 ? 'label' : 'price';
            }
        };
        $shop->setArguments([$name]);
        $factory->setArguments([]);
        self::assertSame("(new \\App\\Shop('Shop\\'s'))->cart()", $emit($factory));
        self::assertSame('(new \App\Shop(17))->cart()', $emit($factory));
        self::assertSame(2, $name->calls);
    }

    public function testResetMethodsFollowTagOrderAndKeepDuplicateEntries()
    {
        [$emit] = self::fixture();
        $shop = new Definition('App\Shop', [42]);
        $factory = (new Definition())->setFactory([$shop, 'cart']);
        foreach (['close', 'flush', 'close'] as $name) {
            $shop->addTag('container.tracked_for_reset', ['method' => $name]);
        }
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame("[\$container->trackForReset(new \\App\\Shop(42), ['close', 'flush', 'close']), 'cart']()", $emit($factory));
        }
    }

    public function testColdArgumentsAreExportedBeforeTheReceiverClass()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $emit = Closure::bind(static fn ($dumper, $definition) => $dumper->addNewInstance($definition), null, PhpDumper::class);
        $exports = new ReflectionProperty(PhpDumper::class, 'exportedVariables');
        for ($i = 0; $i < 4; ++$i) {
            $dumper = new PhpDumper($builder);
            $dumper->dump(['build_time' => 1]);
            (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, new SplObjectStorage());
            $before = $exports->getValue($dumper);
            $name = 'App\Store'.$i;
            $store = new Definition($name, [['sku' => 'book', 'label' => 'book'], 'open']);
            $page = (new Definition())->setFactory([$store, 'load']);
            self::assertSame("(new \\App\\Store$i(['sku' => 'book', 'label' => 'book'], 'open'))->load()", $emit($dumper, $page));
            self::assertSame(['sku', 'book', 'label', 'open', $name], array_keys(array_diff_key($exports->getValue($dumper), $before)));
        }
    }

    public function testOuterArgumentFailureLeavesTheReceiverCacheUntouched()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $emit = Closure::bind(static fn ($dumper, $definition) => $dumper->addNewInstance($definition), null, PhpDumper::class);
        $exports = new ReflectionProperty(PhpDumper::class, 'exportedVariables');
        for ($i = 0; $i < 4; ++$i) {
            $dumper = new PhpDumper($builder);
            $dumper->dump(['build_time' => 1]);
            (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, new SplObjectStorage());
            $before = $exports->getValue($dumper);
            $store = new Definition('App\Store'.$i, [['sku' => 42]]);
            $page = (new Definition(null, [new stdClass()]))->setFactory([$store, 'load']);
            try {
                $emit($dumper, $page);
                self::fail('The outer argument must fail first.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('object or a resource', $e->getMessage());
                self::assertSame($before, $exports->getValue($dumper));
            }
            self::assertSame("(new \\App\\Store$i(['sku' => 42]))->load()", $emit($dumper, $page->setArguments([])));
        }
    }

    private static function fixture(?SplObjectStorage $locals = null): array
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1]);
        $locals ??= new SplObjectStorage();
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $locals);

        return [(new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper), $locals];
    }
}
