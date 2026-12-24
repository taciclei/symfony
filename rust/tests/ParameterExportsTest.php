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
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

final class ParameterExportsTest extends TestCase
{
    public function testNestedKeysComeAfterTheirValuesInTheExportCache()
    {
        $dumper = self::dumper();
        $other = clone $dumper;
        $render = self::renderer();
        $values = ['bag' => ['entry' => 'first', 2 => 'entry', 'last' => 'bag'], 'none' => [], -3 => 42];
        $expected = <<<'PHP'
            [
                'bag' => [
                    'entry' => 'first',
                    2 => 'entry',
                    'last' => 'bag',
                ],
                'none' => [

                ],
                -3 => 42,
            ]
            PHP;
        $enum = false;
        self::assertSame($expected, $render($dumper, $values, 4, $enum));
        self::assertFalse($enum);
        self::assertSame(['first', 'entry', 'bag', 'last', 'none'], array_keys(self::cache($dumper)));
        self::assertSame([], self::cache($other));
        self::assertSame($expected, $render($dumper, $values, 4, $enum));
    }

    public function testEnumCasesUseQualifiedNamesAndPreserveAnEarlierFlag()
    {
        $dumper = self::dumper();
        $render = self::renderer();
        $enum = false;
        $source = $render($dumper, ['mode' => [ExportMode::Shop, ExportUnit::Item]], 8, $enum);
        self::assertTrue($enum);
        self::assertStringContainsString('0 => \ExportMode::Shop,', $source);
        self::assertStringContainsString('1 => \ExportUnit::Item,', $source);
        self::assertSame("[\n\n    ]", $render($dumper, [], 8, $enum));
        self::assertTrue($enum);
        self::assertSame(['mode'], array_keys(self::cache($dumper)));
    }

    public function testNumericKeysAndBinaryLiterals()
    {
        $dumper = self::dumper();
        $render = self::renderer();
        $enum = false;
        foreach ([\PHP_INT_MIN, -1, 0, 1.25, -0.0, \INF, \NAN, true, false, null, "App\\O'Neil", "\xff\0name", '%%value%%'] as $value) {
            self::assertSame("[\n        -3 => ".var_export($value, true).",\n    ]", $render($dumper, [-3 => $value], 8, $enum));
        }
        self::assertSame("[\n        'k' => 'first'.\"\\n\".'next',\n    ]", $render($dumper, ['k' => "first\nnext"], 8, $enum));
    }

    public function testFailuresRetainThePathAndEarlierSideEffects()
    {
        $dumper = self::dumper();
        $render = self::renderer();
        foreach ([new Reference('svc'), new Variable('item'), ExportArgument::Invalid] as $value) {
            $enum = false;
            try {
                $render($dumper, ['mode' => ExportMode::Shop, 'parent' => ['ok' => 'seen', 'bad' => $value], 'later' => 1], 12, $enum);
                self::fail('A special argument was exported.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('"/root/parent/bad"', $e->getMessage());
            }
            self::assertTrue($enum);
            self::assertSame(['mode', 'seen', 'ok'], array_keys(self::cache($dumper)));
        }
    }

    public function testOnlyDynamicDefaultsUseRuntimeLookups()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('prices', ['sku' => 7, 'currency' => 'EUR']);
        $builder->setParameter('mode', ['store' => ExportMode::Shop]);
        $builder->setParameter('region', '%env(SYMFONY_RUST_EXPORT_REGION)%');
        $definition = $builder->register('catalog', stdClass::class)->setPublic(true);
        foreach (['prices', 'mode', 'region'] as $name) {
            $definition->setProperty($name, new Parameter($name));
        }
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $class = 'ExportContainer'.bin2hex(random_bytes(8));
        $options = ['class' => $class, 'debug' => false, 'build_time' => 1];
        $file = tempnam(sys_get_temp_dir(), 'default-params');
        $env = $_ENV;
        try {
            $source = $dumper->dump($options);
            self::assertSame($source, $dumper->dump($options));
            self::assertStringContainsString("\$container->parameters['prices']", $source);
            self::assertStringContainsString("\$container->getParameter('mode')", $source);
            file_put_contents($file, $source);
            require $file;
            foreach (['east', 'west'] as $region) {
                $_ENV['SYMFONY_RUST_EXPORT_REGION'] = $region;
                $catalog = (new $class())->get('catalog');
                self::assertSame(['sku' => 7, 'currency' => 'EUR'], $catalog->prices);
                self::assertSame(['store' => ExportMode::Shop], $catalog->mode);
                self::assertSame($region, $catalog->region);
            }
        } finally {
            $_ENV = $env;
            unlink($file);
        }
    }

    private static function dumper(): PhpDumper
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);

        return $dumper;
    }

    private static function renderer(): Closure
    {
        return Closure::bind(static fn ($d, $values, $indent, &$enum) => $d->exportParameters($values, '/root', $indent, $enum), null, PhpDumper::class);
    }

    private static function cache(PhpDumper $dumper): array
    {
        return (new ReflectionProperty($dumper, 'exportedVariables'))->getValue($dumper);
    }
}

enum ExportMode: string
{
    case Shop = 'shop';
}

enum ExportUnit
{
    case Item;
}

enum ExportArgument implements ArgumentInterface
{
    case Invalid;

    public function getValues(): array
    {
        return [];
    }

    public function setValues(array $values): void
    {
    }
}
