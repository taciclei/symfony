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
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

final class DynamicFactoriesTest extends TestCase
{
    public function testReceiverAndArgumentsAreReadAgain()
    {
        $create = $this->fixture();
        $d = new Definition('Shop\Page');
        for ($i = 0; $i < 4; ++$i) {
            $d->setArguments([])->setFactory([new Variable('store'.$i), 'load']);
            self::assertSame("return (([\$store$i, 'load']()));\n", $create($d, 'return (('));
            $d->setFactory([new Reference('service_container'), 'get'])->setArguments(['id' => 'shop.'.$i]);
            self::assertSame("\$container->get(id: 'shop.$i')", $create($d));
        }
    }

    public function testFirstClassReceiversRetainTheCallableShape()
    {
        $create = $this->fixture();
        $d = (new Definition(Closure::class))->setFactory([Closure::class, 'fromCallable']);
        $service = new Reference('service_container');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('$container->__invoke(...)', $create($d->setArguments([$service])));
            self::assertSame('$container->has(...)', $create($d->setArguments([[$service, 'has']])));
            self::assertSame("[\$local, 'has'](...)", $create($d->setArguments([[new Variable('local'), 'has']])));
        }
    }

    public function testCustomVariableKeepsItsStringConversion()
    {
        $create = $this->fixture();
        $target = new class('unused') extends Variable {
            public int $calls = 0;

            public function __toString(): string
            {
                return 'changed'.++$this->calls;
            }
        };
        $d = (new Definition())->setFactory([$target, 'read']);
        for ($i = 1; $i <= 4; ++$i) {
            self::assertSame("[\$changed$i, 'read']()", $create($d));
            self::assertSame($i, $target->calls);
        }
    }

    public function testReferencesInArgumentsStayLive()
    {
        $create = $this->fixture();
        $value = 7;
        $d = (new Definition(null, [&$value]))->setFactory([new Variable('store'), 'get']);
        foreach ([7, 0, -1, 9] as $value) {
            self::assertSame("[\$store, 'get']($value)", $create($d));
        }
    }

    public function testMappedDefinitionUsesItsAssignedVariable()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        $create = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
        $source = new Definition('Shop\Store');
        $variables = new SplObjectStorage();
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $variables);
        $d = (new Definition())->setFactory([$source, 'read']);
        for ($i = 0; $i < 4; ++$i) {
            $variables[$source] = new Variable('source'.$i);
            self::assertSame("\$source{$i}->read()", $create($d));
        }
    }

    public function testInvalidMethodKeepsTheDumperException()
    {
        $create = $this->fixture();
        $d = (new Definition())->setFactory([new Variable('store'), 'get']);
        $create($d);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot dump definition because of invalid factory method (wrong-name).');
        $create($d->setFactory([new Variable('store'), 'wrong-name']));
    }

    private function fixture(): Closure
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();

        return (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
    }
}
