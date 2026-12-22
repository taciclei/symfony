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
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class ServiceClassesTest extends TestCase
{
    public function testChangingServiceClassPreservesExportOrder()
    {
        [$service, $emit, $exports] = $this->service();
        $expected = [];
        foreach (['Cart', 'Shop\Cart', '\Shop\Cart', 'Cart', "Shop\\\xff", 'Shop\\'.str_repeat('C', 64)] as $name) {
            $service->setClass($name);
            $expected[$name] = var_export($name, true);
            self::assertSame("        return \$container->services['cart'] = new \\".ltrim($name, '\\')."();\n", $emit($service));
            self::assertSame($expected, $exports());
        }
    }

    public function testInvalidClassStillReportsTheService()
    {
        [$service, $emit] = $this->service();
        $emit($service);
        $service->setClass('Shop\Invalid-Class');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"\'Shop\\\\Invalid-Class\'" is not a valid class name for the "cart" service.');
        $emit($service);
    }

    public function testCustomDefinitionStillCallsItsGetter()
    {
        [$service, $emit] = $this->service();
        $emit($service);
        $custom = new class extends Definition {
            public int $reads = 0;

            public function getClass(): ?string
            {
                if (++$this->reads > 1) {
                    throw new LogicException('Second class read.');
                }

                return 'Shop\Cart';
            }
        };
        try {
            $emit($custom);
            self::fail('Expected the constructor to read the class again.');
        } catch (LogicException $e) {
            self::assertSame('Second class read.', $e->getMessage());
        }
        self::assertSame(2, $custom->reads);
    }

    public function testCustomBuilderReceivesEveryNewExport()
    {
        $builder = new class extends ContainerBuilder {
            public array $seen = [];

            public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
            {
                if ("'Cart'" === $value || "'Shelf'" === $value) {
                    $this->seen[] = $value;
                    $value = "'Custom".substr($value, 1);
                }

                return parent::resolveEnvPlaceholders($value, $format, $usedEnvs);
            }
        };
        [$service, $emit] = $this->service($builder);
        foreach (['Cart', 'Cart', 'Shelf'] as $name) {
            self::assertStringContainsString('new \Custom'.$name.'()', $emit($service->setClass($name)));
        }
        self::assertSame(["'Cart'", "'Shelf'"], $builder->seen);
    }

    private function service(?ContainerBuilder $builder = null): array
    {
        $builder ??= new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        $service = (new Definition('Cart'))->setPublic(true);
        (new ReflectionProperty(ContainerBuilder::class, 'definitions'))->setValue($builder, ['cart' => $service]);

        return [
            $service,
            (fn (Definition $definition) => $this->addServiceInstance('cart', $definition, true))->bindTo($dumper, $dumper),
            (fn () => $this->exportedVariables)->bindTo($dumper, $dumper),
        ];
    }
}
