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
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\Reference;

final class ParameterDefaultsTest extends TestCase
{
    public function testStaticAndDynamicRowsKeepTheirOwnOrder()
    {
        [$dumper] = self::prepare([
            'first' => ['name' => "Shop\\Owner's", 'mode' => DefaultProductMode::Retail],
            'label' => '0 => label',
            'second' => DefaultProductMode::Retail,
            'end' => [-1 => 7],
        ]);
        $other = clone $dumper;
        $source = self::render($dumper);
        self::assertSame(['first' => true, 'second' => true], self::dynamic($dumper));
        self::assertSame(["Shop\\Owner's", 'name', 'mode', 'first', '0 => label', 'label', 'second', 'end'], self::keys($dumper));
        self::assertSame([], self::keys($other));
        self::assertSame([], self::dynamic($other));
        self::assertStringContainsString("'first' => false,\n        'second' => false,", $source);
        self::assertStringContainsString("'label' => '0 => label',\n            'end' => [", $source);
        self::assertSame($source, self::render($dumper));
    }

    public function testLiteralLookupTextStaysStatic()
    {
        [$dumper] = self::prepare([
            'example' => '$container->getEnv(\'SKU\')',
            'dir' => '$container->targetDir.\'\'',
            'cost' => 'x$container->getEnv("SKU")',
            'keys' => [\PHP_INT_MIN => "zero\0one", 5 => "a\nb"],
        ]);
        $source = self::render($dumper);
        self::assertSame([], self::dynamic($dumper));
        self::assertStringContainsString('private $loadedDynamicParameters = [];', $source);
        self::assertStringContainsString("'example' => ", $source);
        self::assertStringContainsString(var_export(\PHP_INT_MIN, true).' => ', $source);
    }

    public function testRepeatedEnvironmentPlaceholdersAreCountedOncePerDistinctExport()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('area', '%env(SYMFONY_RUST_DEFAULT_REGION)%');
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);
        $variable = $builder->getParameter('area');
        $expected = $builder->getEnvCounters();
        $expected['SYMFONY_RUST_DEFAULT_REGION'] += 2;
        self::replace($builder, ['region' => $variable, 'list' => [$variable, 'id:'.$variable, 'id:'.$variable]]);
        $source = self::render($dumper);
        self::assertSame(['region' => true, 'list' => true], self::dynamic($dumper));
        self::assertSame($expected, $builder->getEnvCounters());
        self::assertSame(4, substr_count($source, '$container->getEnv('));
        self::assertSame($source, self::render($dumper));
        self::assertSame($expected, $builder->getEnvCounters());
    }

    public function testBadNameIsResolvedBeforeItsValue()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('source', '%env(SYMFONY_RUST_DEFAULT_NAME)%');
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);
        self::replace($builder, ['ok' => DefaultProductMode::Retail, $builder->getParameter('source') => new Reference('bad')]);
        try {
            self::render($dumper);
            self::fail('A parameter name containing an environment variable was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Parameter name cannot use env parameters: "%env(SYMFONY_RUST_DEFAULT_NAME)%".', $e->getMessage());
        }
        self::assertSame(['ok' => true], self::dynamic($dumper));
        self::assertSame(['ok'], self::keys($dumper));
    }

    public function testExceptionKeepsPreviouslyPublishedRowsOnly()
    {
        [$dumper] = self::prepare(['mode' => DefaultProductMode::Retail, 'invalid' => ['sku' => '123', 'next' => new Reference('cart')], 'later' => true]);
        try {
            self::render($dumper);
            self::fail('A service reference was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('"/0/next"', $e->getMessage());
        }
        self::assertSame(['mode' => true], self::dynamic($dumper));
        self::assertSame(['mode', 123, 'sku'], self::keys($dumper));
    }

    public function testReplacingTheBagDoesNotFreezeOldValues()
    {
        [$dumper, $builder] = self::prepare(['item' => 1]);
        self::assertStringContainsString("'item' => 1,", self::render($dumper));
        $item = 2;
        self::replace($builder, ['item' => &$item]);
        self::assertStringContainsString("'item' => 2,", self::render($dumper));
        $item = 3;
        self::assertStringContainsString("'item' => 3,", self::render($dumper));
        self::replace($builder, ['mode' => DefaultProductMode::Retail]);
        self::assertStringContainsString("'mode' => \DefaultProductMode::Retail,", self::render($dumper));
        self::assertSame(['mode' => true], self::dynamic($dumper));
    }

    private static function prepare(array $values): array
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);
        self::replace($builder, $values);

        return [$dumper, $builder];
    }

    private static function replace(ContainerBuilder $builder, array $values): void
    {
        (new ReflectionProperty(Container::class, 'parameterBag'))->setValue($builder, new FrozenParameterBag($values));
    }

    private static function render(PhpDumper $dumper): string
    {
        return Closure::bind(static fn () => $dumper->addDefaultParametersMethod(), null, PhpDumper::class)();
    }

    private static function keys(PhpDumper $dumper): array
    {
        return array_keys((new ReflectionProperty($dumper, 'exportedVariables'))->getValue($dumper));
    }

    private static function dynamic(PhpDumper $dumper): array
    {
        return (new ReflectionProperty($dumper, 'dynamicParameters'))->getValue($dumper);
    }
}

enum DefaultProductMode
{
    case Retail;
}
