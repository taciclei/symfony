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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

final class InstanceSharingTest extends TestCase
{
    public function testPublicationUsesTheRegisteredVisibilityAndLiveFlags()
    {
        $registered = (new Definition())->setPublic(true);
        $definition = new Definition(stdClass::class);
        [$dumper, $create] = $this->generator('1', $registered);
        $single = new ReflectionProperty($dumper, 'singleUsePrivateIds');
        $single->setValue($dumper, [1 => null]);
        self::assertSame("        return \$container->services['1'] = new \\stdClass();\n", $create($definition));
        $registered->setPublic(false);
        self::assertSame("        return \$container->privates['1'] = new \\stdClass();\n", $create($definition));
        $single->setValue($dumper, [1 => false]);
        self::assertSame("        return new \\stdClass();\n", $create($definition));
        $single->setValue($dumper, []);
        $definition->setShared(false);
        self::assertSame("        return new \\stdClass();\n", $create($definition));
        $definition->setShared(true)->addMethodCall('withName', ['x'], true)->addMethodCall('configure');
        self::assertSame("        return new \\stdClass();\n", $create($definition));
        self::assertSame("        \$instance = new \\stdClass();\n", $create($definition, false));
    }

    public function testCircularGuardReadsTheGraphAfterArgumentResolution()
    {
        $definition = (new Definition(stdClass::class))->setPublic(true);
        [$dumper, $create] = $this->generator('cart', $definition);
        $create($definition);
        $map = new ReflectionProperty($dumper, 'circularReferences');
        $early = new ReflectionProperty($dumper, 'sharesBeforeSetup');
        $definition->setArguments([$this->argument(static function () use ($map, $dumper, $definition) {
            $map->setValue($dumper, ['cart' => []]);
            $definition->setPublic(false);
        })]);
        $code = $create($definition, false);
        self::assertStringContainsString("if (isset(\$container->services['cart']))", $code);
        self::assertStringEndsWith("        \$container->services['cart'] = \$instance;\n", $code);
        self::assertTrue($early->getValue($dumper));

        $early->setValue($dumper, false);
        $definition->setArguments([$this->argument(static function () use ($map, $dumper) {
            $map->setValue($dumper, []);
        })]);
        self::assertStringNotContainsString('isset(', $create($definition, false));
        self::assertFalse($early->getValue($dumper));
    }

    public function testOnlyTheFinalMethodRowLivesThroughConstruction()
    {
        $definition = new Definition(stdClass::class);
        [, $create] = $this->generator('item', $definition);
        $create($definition);
        $first = new stdClass();
        $last = new stdClass();
        $definition->addMethodCall('setFirst', [$first])->addMethodCall('setLast', [$last]);
        $first = WeakReference::create($first);
        $last = WeakReference::create($last);
        $definition->setArguments([$this->argument(static function () use ($definition, $first, $last) {
            $definition->setMethodCalls();
            self::assertNull($first->get());
            self::assertNotNull($last->get());
        })]);
        $create($definition, false);
        self::assertNull($last->get());
    }

    public function testCustomGettersRunBeforeTheVisibilityLookup()
    {
        $definition = new class(stdClass::class) extends Definition {
            public array $trace = [];

            public function getMethodCalls(): array
            {
                $this->trace[] = 'calls';

                return [];
            }

            public function isShared(): bool
            {
                $this->trace[] = 'shared';

                return false;
            }

            public function isPublic(): bool
            {
                $this->trace[] = 'visibility';

                return true;
            }
        };
        [, $create] = $this->generator('page', $definition);
        $create($definition);
        self::assertSame(['calls', 'shared', 'visibility'], $definition->trace);
    }

    public function testMissingDefinitionStillThrowsForUnsharedService()
    {
        [, $create] = $this->generator('absent', null);
        $this->expectException(ServiceNotFoundException::class);
        $create((new Definition(stdClass::class))->setShared(false));
    }

    private function argument(Closure $read): ServiceClosureArgument
    {
        return new class($read) extends ServiceClosureArgument {
            public function __construct(private Closure $read)
            {
                parent::__construct(42);
            }

            public function getValues(): array
            {
                ($this->read)();

                return parent::getValues();
            }
        };
    }

    private function generator(string $id, ?Definition $registered): array
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        (new ReflectionProperty(ContainerBuilder::class, 'definitions'))->setValue($builder, $registered ? [$id => $registered] : []);
        $method = new ReflectionMethod($dumper, 'addServiceInstance');

        return [$dumper, static fn (Definition $definition, bool $simple = true) => $method->invoke($dumper, $id, $definition, $simple)];
    }
}
