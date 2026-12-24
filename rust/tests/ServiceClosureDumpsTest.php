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
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class ServiceClosureDumpsTest extends TestCase
{
    public function testCompiledClosuresKeepTheirMetadataAndServiceLifetimes()
    {
        $builder = new ContainerBuilder();
        $builder->register('shared', stdClass::class)->setPublic(true);
        $builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
        $builder->register('controller', stdClass::class)->setPublic(true)
            ->setProperty('one', new ServiceClosureArgument(new TypedReference('shared', '?stdClass')))
            ->setProperty('many', new ServiceClosureArgument(new Reference('fresh')));
        $builder->compile();
        $class = 'ClosureContainer'.bin2hex(random_bytes(8));
        $file = tempnam(sys_get_temp_dir(), 'service-closure');
        try {
            file_put_contents($file, (new PhpDumper($builder))->dump(['class' => $class, 'debug' => false]));
            require $file;
            $container = new $class();
            $controller = $container->get('controller');
            self::assertFalse($container->initialized('shared'));
            $one = $controller->one;
            $many = $controller->many;
            $function = new ReflectionFunction($one);
            self::assertSame('?stdClass', (string) $function->getReturnType());
            self::assertSame(['name' => 'shared', 'class' => 'stdClass'], $function->getAttributes(Closure::class)[0]->getArguments());
            self::assertSame($one(), $one());
            self::assertSame($one(), $container->get('shared'));
            self::assertNotSame($many(), $many());
        } finally {
            unlink($file);
        }
    }

    public function testAliasOnlyChangesTheBody()
    {
        [$dumper] = $this->dumper();
        $ref = new TypedReference('alias', 'App\Item');
        $code = $this->render($dumper, $ref);
        self::assertSame(<<<'PHP'
            #[\Closure(name: 'alias')] fn (): \App\Item => ($container->services['leaf'] ??= new \stdClass())
            PHP, $code);
        self::assertSame(['stdClass', 'alias'], array_keys($this->state($dumper)));
        self::assertSame($code, $this->render($dumper, $ref));
    }

    public function testNullableAndCompoundTypesPreserveTheirSpelling()
    {
        [$dumper] = $this->dumper();
        $values = [
            ['?App\A', 1, '?\App\A'],
            ['App\A|B', 0, '\App\A|\B'],
            ['App\A&B', 1, '\App\A&\B'],
            ['C', 2, '?\C'],
            ['?C', 3, '?\C'],
            ['D', 4, '?\D'],
        ];
        foreach ($values as [$type, $mode, $expected]) {
            $ref = new TypedReference('leaf', $type, $mode);
            self::assertStringContainsString('fn (): '.$expected.' => ', $this->render($dumper, $ref));
        }
    }

    public function testMissingAndUninitializedReferences()
    {
        [$dumper] = $this->dumper();
        $ref = new TypedReference('missing', 'App\Item', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        self::assertSame(<<<'PHP'
            #[\Closure(name: 'missing')] fn (): ?\App\Item => null
            PHP, $this->render($dumper, $ref));
        $ref = new Reference('leaf', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        self::assertStringEndsWith("=> (\$container->services['leaf'] ?? null)", $this->render($dumper, $ref));
    }

    public function testLiveDefinitionCanChangeBetweenDumps()
    {
        [$dumper, $builder] = $this->dumper();
        $ref = new Reference('leaf');
        self::assertStringContainsString("class: 'stdClass'", $this->render($dumper, $ref));
        $builder->getDefinition('leaf')->setClass('leaf')->setShared(false);
        self::assertSame(<<<'PHP'
            #[\Closure(name: 'leaf')] fn () => (new \leaf())
            PHP, $this->render($dumper, $ref));
    }

    public function testLongNamesAndBinaryLiteralsUseTheExportCache()
    {
        [$dumper, $builder] = $this->dumper();
        $name = 'App\Catalog\Domain\Handler\PersistCatalogChanges';
        $builder->getDefinition('leaf')->setClass($name);
        $code = $this->render($dumper, new Reference('leaf'));
        self::assertStringContainsString('class: '.var_export($name, true), $code);
        self::assertStringContainsString('new \\'.$name.'()', $code);
        self::assertSame([$name, 'leaf'], array_keys($this->state($dumper)));
        $text = "name'\\\xff";
        self::assertSame('fn () => '.var_export($text, true), $this->render($dumper, $text));
    }

    public function testTheArgumentGetterRunsOnceAndTheScopeIsRestoredAfterAnException()
    {
        [$dumper] = $this->dumper();
        $scope = new SplObjectStorage();
        $property = new ReflectionProperty($dumper, 'definitionVariables');
        $property->setValue($dumper, $scope);
        $ref = new class('leaf', 'Item') extends TypedReference {
            public int $calls = 0;

            public function getType(): string
            {
                ++$this->calls;

                throw new LogicException('type failure');
            }
        };
        $arg = new class($ref) extends ServiceClosureArgument {
            public int $calls = 0;

            public function getValues(): array
            {
                ++$this->calls;

                return parent::getValues();
            }
        };
        try {
            Closure::bind(static fn () => $dumper->dumpValue($arg), null, PhpDumper::class)();
            self::fail('The type getter must run after dumping the body.');
        } catch (LogicException $e) {
            self::assertSame('type failure', $e->getMessage());
        }
        self::assertSame(1, $ref->calls);
        self::assertSame(1, $arg->calls);
        self::assertSame($scope, $property->getValue($dumper));
        self::assertSame(['stdClass'], array_keys($this->state($dumper)));
    }

    public function testLiteralsParametersAndNestedArraysKeepTheirTypes()
    {
        [$dumper] = $this->dumper();
        foreach ([null, false, 42, \PHP_INT_MIN, -0.0] as $value) {
            self::assertSame('fn () => '.var_export($value, true), $this->render($dumper, $value));
        }
        self::assertSame('fn () => 42', $this->render($dumper, '%answer%'));
        self::assertSame("fn () => '100%'", $this->render($dumper, '100%%'));
        self::assertSame('fn () => [[true], 2, NULL]', $this->render($dumper, [[true], 2, null]));
    }

    private function dumper(): array
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('answer', 42);
        $builder->register('leaf', stdClass::class)->setPublic(true);
        $builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
        $builder->setAlias('alias', 'leaf')->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);

        return [$dumper, $builder];
    }

    private function render(PhpDumper $dumper, mixed $value): string
    {
        return Closure::bind(static fn () => $dumper->dumpValue(new ServiceClosureArgument($value)), null, PhpDumper::class)();
    }

    private function state(PhpDumper $dumper): array
    {
        return Closure::bind(static fn () => $dumper->exportedVariables, null, PhpDumper::class)();
    }
}
