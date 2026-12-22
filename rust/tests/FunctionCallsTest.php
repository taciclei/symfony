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

final class FunctionCallsTest extends TestCase
{
    public function testFactoryQualificationAndNamedArguments()
    {
        [$create] = $this->fixture();
        $service = new Definition('Shop\Page', ['index' => 3]);
        foreach (['Shop\make', '\Shop\make', 'Shop\make'] as $factory) {
            $service->setFactory($factory);
            for ($i = 0; $i < 4; ++$i) {
                self::assertSame("return ((\\Shop\\make(index: 3)));\n", $create($service, 'return (('));
            }
        }
    }

    public function testLiveFactoryAndArgumentChanges()
    {
        [$create] = $this->fixture();
        $service = new Definition('Shop\Page');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('\build()', $create($service->setFactory('build')));
            self::assertSame("0\\build([$i, NULL])", $create($service->setArguments([[$i, null]]), '0'));
            self::assertSame('\Shop\Page::build()', $create($service->setArguments([])->setFactory('Shop\Page::build')));
            self::assertSame('new \Shop\Page()', $create($service->setFactory(null)));
        }
    }

    public function testSpecialFactoryBranches()
    {
        [$create] = $this->fixture();
        $service = new Definition('Shop\Page');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('8', $create($service->setFactory('current')->setArguments([[8]])));
            self::assertSame('\current([8, 9])', $create($service->setArguments([[8, 9]])));
            self::assertSame('\current([8])', $create($service->setFactory('\current')->setArguments([[8]])));
            self::assertSame('\strval(...)', $create($service->setFactory(['Closure', 'fromCallable'])->setArguments(['strval'])));
        }
    }

    public function testConfiguratorCopiesTheOriginalBytes()
    {
        [, $configure] = $this->fixture();
        $service = new Definition();
        foreach (['prepare', 'Shop\setup', '\Shop\setup', "f\xff\0", '100%'] as $name) {
            self::assertSame('        '.$name."(\$v\0\xff);\n", $configure($service->setConfigurator($name), "v\0\xff"));
        }
        foreach ([null, '', '0'] as $empty) {
            self::assertSame('', $configure($service->setConfigurator($empty)));
        }
    }

    public function testOverriddenGettersCanChangeTheFactory()
    {
        [$create, $configure] = $this->fixture();
        $service = new class extends Definition {
            public int $reads = 0;

            public function getArguments(): array
            {
                $this->setFactory('make_'.++$this->reads);

                return [$this->reads];
            }

            public function getConfigurator(): string
            {
                return 'prepare_'.$this->reads;
            }
        };
        for ($i = 1; $i < 5; ++$i) {
            self::assertSame("\\make_$i($i)", $create($service));
            self::assertSame("        prepare_$i(\$instance);\n", $configure($service));
        }
    }

    public function testInvalidFactoryAfterSuccessfulExport()
    {
        [$create] = $this->fixture();
        $service = (new Definition())->setFactory('make');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('\make()', $create($service));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Cannot dump definition because of invalid class name ('2broken').");
        $create($service->setFactory('2broken'));
    }

    private function fixture(): array
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();

        return [
            (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper),
            (new ReflectionMethod($dumper, 'addServiceConfigurator'))->getClosure($dumper),
        ];
    }
}
