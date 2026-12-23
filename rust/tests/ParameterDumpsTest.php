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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\EmptyParameterValueException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as DumpException;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;

final class ParameterDumpsTest extends TestCase
{
    public function testFrozenScalarsAndUnresolvedNames()
    {
        $builder = new ContainerBuilder();
        $values = ['nothing' => null, 'number' => \PHP_INT_MIN, 'off' => false, 'decimal' => 0.125, 'empty' => [], 'Label' => '%%rate%%', 'quote' => "App\\O'Neil"];
        foreach ($values as $key => $value) {
            $builder->setParameter($key, $value);
        }
        $dumper = self::dumper($builder);
        $render = self::renderer();
        foreach ($values as $name => $value) {
            $expected = match ($name) {
                'empty' => '[]',
                'Label' => "'%rate%'",
                default => var_export($value, true),
            };
            self::assertSame($expected, $render($dumper, new Parameter($name)));
            self::assertSame($expected, $render($dumper, '%'.$name.'%'));
        }
        foreach (['label', '0', 'absent', "it's\\here"] as $name) {
            self::assertSame('$container->getParameter('.var_export($name, true).')', $render($dumper, new Parameter($name)));
        }
    }

    public function testArraySlotPopulatesOnlyTheCurrentCacheInOrder()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('labels', ['sku' => 'A', 4 => ['sku' => 'B', '1', 'A'], 'off' => false]);
        $dumper = self::dumper($builder);
        $other = clone $dumper;
        $cache = new ReflectionProperty($dumper, 'exportedVariables');
        $render = self::renderer();
        $expected = "\$container->parameters['labels']";
        self::assertSame($expected, $render($dumper, '%labels%'));
        self::assertSame(['sku', 'A', 'B', 1, 'off'], array_keys($cache->getValue($dumper)));
        self::assertSame([], $cache->getValue($other));
        self::assertSame($expected, $render($dumper, new Parameter('labels')));
        self::assertSame(['sku', 'A', 'B', 1, 'off'], array_keys($cache->getValue($dumper)));
    }

    public function testTheGeneratedServiceReadsDynamicParametersAtRuntime()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('label', 'Store');
        $builder->setParameter('items', ['sku' => 7]);
        $builder->setParameter('region', '%env(SYMFONY_RUST_TEST_REGION)%');
        $builder->setParameter('regions', ['%env(SYMFONY_RUST_TEST_REGION)%']);
        $controller = $builder->register('controller', stdClass::class)->setPublic(true);
        foreach (['label', 'items', 'region', 'regions'] as $name) {
            $controller->setProperty($name, new Parameter($name));
        }
        $dumper = self::dumper($builder);
        $class = 'ParameterContainer'.bin2hex(random_bytes(8));
        $file = tempnam(sys_get_temp_dir(), 'parameter-dump');
        $original = $_ENV;
        try {
            $code = $dumper->dump(['class' => $class, 'debug' => false, 'build_time' => 1]);
            self::assertStringContainsString("\$container->getParameter('regions')", $code);
            file_put_contents($file, $code);
            require $file;
            foreach (['north', 'south'] as $region) {
                $_ENV['SYMFONY_RUST_TEST_REGION'] = $region;
                $service = (new $class())->get('controller');
                self::assertSame(['label' => 'Store', 'items' => ['sku' => 7], 'region' => $region, 'regions' => [$region]], (array) $service);
            }
        } finally {
            $_ENV = $original;
            unlink($file);
        }
    }

    public function testTheCurrentBagCanOverrideBothLookups()
    {
        $builder = new ContainerBuilder();
        $dumper = self::dumper($builder);
        $bag = new class extends FrozenParameterBag {
            public array $calls = [];

            public function has(string $name): bool
            {
                $this->calls[] = 'has '.$name;

                return 'item' === $name;
            }

            public function get(string $name): string
            {
                $this->calls[] = 'get '.$name;

                return 'current';
            }
        };
        (new ReflectionProperty(Container::class, 'parameterBag'))->setValue($builder, $bag);
        $render = self::renderer();
        self::assertSame("'current'", $render($dumper, '%item%'));
        self::assertSame("\$container->getParameter('missing')", $render($dumper, '%missing%'));
        self::assertSame(['has item', 'get item', 'has missing'], $bag->calls);
    }

    public function testRequiredValuesStillThrow()
    {
        $builder = new ContainerBuilder();
        $dumper = self::dumper($builder);
        $bag = new FrozenParameterBag(['required' => []], [], ['required' => 'Select an item.']);
        (new ReflectionProperty(Container::class, 'parameterBag'))->setValue($builder, $bag);
        $this->expectException(EmptyParameterValueException::class);
        $this->expectExceptionMessage('Select an item.');
        self::renderer()($dumper, '%required%');
    }

    public function testFailedLeafPreservesEarlierExportsAndStopsTraversal()
    {
        $builder = new ContainerBuilder();
        $dumper = self::dumper($builder);
        $bag = new FrozenParameterBag(['broken' => ['first', 'bad' => new stdClass(), 'unseen']]);
        (new ReflectionProperty(Container::class, 'parameterBag'))->setValue($builder, $bag);
        try {
            self::renderer()($dumper, new Parameter('broken'));
            self::fail('The object must reject the dump.');
        } catch (DumpException $e) {
            self::assertStringContainsString('stdClass', $e->getMessage());
        }
        self::assertSame(['first', 'bad'], array_keys((new ReflectionProperty($dumper, 'exportedVariables'))->getValue($dumper)));
    }

    private static function renderer(): Closure
    {
        return Closure::bind(static fn ($dumper, $value) => $dumper->dumpValue($value), null, PhpDumper::class);
    }

    private static function dumper(ContainerBuilder $builder): PhpDumper
    {
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);

        return $dumper;
    }
}
