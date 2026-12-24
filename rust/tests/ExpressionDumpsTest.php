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
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Component\ExpressionLanguage\SyntaxError;

final class ExpressionDumpsTest extends TestCase
{
    public function testEmptyAndSparseArguments()
    {
        $emit = self::emitter();
        $factory = (new Definition('int'))->setFactory('@=args.count()');
        $empty = 'new \Symfony\Component\DependencyInjection\Argument\ServiceLocator($container->getService ??= $container->getService(...), [], [])';
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('return ((($args = '.$empty.') ? ($args->count()) : null));'."\n", $emit($factory, 'return ('));
            $factory->setArguments([\PHP_INT_MIN => false, 3 => null, 'label' => "A'B"]);
            $code = $emit($factory);
            self::assertStringContainsString('-9223372036854775807-1 => [false],', $code);
            self::assertStringContainsString('3 => [NULL],', $code);
            self::assertStringContainsString("'label' => ['A\\'B'],", $code);
            $factory->setArguments([]);
        }
    }

    public function testResolvedAliasAndTypeAreVisibleToTheExpression()
    {
        $emit = self::emitter();
        $factory = (new Definition('array', ['key' => new TypedReference('alias', 'Shop\Item')]))->setFactory('@=args.getProvidedServices()');
        for ($i = 0; $i < 3; ++$i) {
            $code = $emit($factory);
            self::assertStringContainsString("'key' => ['services', 'product', 'getProductService', false]", $code);
            self::assertStringContainsString("'key' => 'Shop\\\\Item'", $code);
            self::assertStringEndsWith(' ? ($args->getProvidedServices()) : null)', $code);
        }
    }

    public function testArgumentsAreReadAgainAfterTheFactoryCallback()
    {
        $emit = self::emitter();
        $factory = new class('int', [1]) extends Definition {
            public array $events = [];

            public function getArguments(): array
            {
                $this->events[] = 'read';

                return parent::getArguments();
            }

            public function getFactory(): string|array|null
            {
                $this->events[] = 'factory';
                $this->setArguments([42]);

                return '@=arg(0)';
            }
        };
        self::assertStringContainsString('0 => [42]', $emit($factory));
        self::assertSame(['read', 'factory', 'read'], $factory->events);
    }

    public function testReferenceChangesAndInvalidArgumentPrecedeSyntaxErrors()
    {
        $emit = self::emitter();
        $number = 1;
        $factory = (new Definition('int', [&$number]))->setFactory('@=arg(0)');
        self::assertStringContainsString('0 => [1]', $emit($factory));
        $number = 2;
        self::assertStringContainsString('0 => [2]', $emit($factory));
        $factory->setArguments([new Reference('missing')])->setFactory('@=arg(');
        try {
            $emit($factory);
            self::fail('The missing argument must be resolved first.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('missing', $e->getId());
        }
        $factory->setArguments([]);
        $this->expectException(SyntaxError::class);
        $emit($factory);
    }

    public function testProviderCanReenterAndRetryAfterFailure()
    {
        $provider = new class implements ExpressionFunctionProviderInterface {
            public int $calls = 0;
            public Closure $inspect;

            public function getFunctions(): array
            {
                return [new ExpressionFunction('price', function ($value) {
                    ($this->inspect)();
                    if (2 === ++$this->calls) {
                        throw new LogicException('retry');
                    }

                    return $value.' + '.$this->calls;
                }, static fn ($context, $value) => $value)];
            }
        };
        $emit = self::emitter($provider);
        $provider->inspect = static function () use ($emit) {
            self::assertStringContainsString('0 => [7]', $emit((new Definition('int', [7]))->setFactory('@=arg(0)')));
        };
        $factory = (new Definition('int'))->setFactory('@=price(args.count())');
        self::assertStringContainsString('$args->count() + 1', $emit($factory));
        try {
            $emit($factory);
            self::fail('The provider must run again.');
        } catch (LogicException $e) {
            self::assertSame('retry', $e->getMessage());
        }
        self::assertStringContainsString('$args->count() + 3', $emit($factory));
        self::assertSame(3, $provider->calls);
    }

    public function testCompiledFactoryRunsWithTheCurrentValues()
    {
        $builder = new ContainerBuilder();
        $cart = $builder->register('cart', stdClass::class)->setPublic(true);
        foreach ([0, 1, 8] as $size) {
            $id = 'price'.$size;
            $builder->register($id, 'int')->setFactory('@=args.count() + 40')->setArguments(array_fill(0, $size, true));
            $cart->setProperty($id, new Reference($id));
        }
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $options = ['class' => 'ExpressionDumpsCartContainer', 'debug' => false, 'build_time' => 1];
        $code = $dumper->dump($options);
        self::assertSame($code, $dumper->dump($options));
        eval('?>'.$code);
        $cart = new ExpressionDumpsCartContainer()->get('cart');
        self::assertSame([40, 41, 48], [$cart->price0, $cart->price1, $cart->price8]);
    }

    private static function emitter(?ExpressionFunctionProviderInterface $provider = null): Closure
    {
        $builder = new ContainerBuilder();
        if ($provider) {
            $builder->addExpressionLanguageProvider($provider);
        }
        $builder->register('product', stdClass::class)->setPublic(true);
        $builder->setAlias('alias', 'product')->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false, 'build_time' => 1]);

        return Closure::bind(static fn ($factory, $prefix = '') => $dumper->addNewInstance($factory, $prefix), null, PhpDumper::class);
    }
}
