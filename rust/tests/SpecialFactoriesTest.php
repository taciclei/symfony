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
use Symfony\Component\DependencyInjection\Exception\OutOfBoundsException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Variable;

final class SpecialFactoriesTest extends TestCase
{
    public function testCurrentOnlyProjectsTwoZeroKeys()
    {
        $create = $this->fixture();
        $d = (new Definition('Shop\Page'))->setFactory('current');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame("return (($i));\n", $create($d->setArguments([[$i]]), 'return (('));
            self::assertSame('\current([])', $create($d->setArguments([[]])));
            self::assertSame('\current([7, 8])', $create($d->setArguments([[7, 8]])));
            self::assertSame('\current([1 => 9])', $create($d->setArguments([[1 => 9]])));
            self::assertSame('\current([9])', $create($d->setArguments([1 => [9]])));
            self::assertSame('\current(source: [9])', $create($d->setArguments(['source' => [9]])));
        }
    }

    public function testCurrentRetainsTheInnerExpression()
    {
        $create = $this->fixture();
        $d = (new Definition())->setFactory('current');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('0$page', $create($d->setArguments([[new Variable('page')]]), '0'));
            self::assertSame("['sku' => 7, 'active' => false]", $create($d->setArguments([[['sku' => 7, 'active' => false]]])));
            self::assertSame("return NULL;\n", $create($d->setArguments([[null]]), 'return '));
        }
    }

    public function testChangingCallableFormKeepsTheSameReceiver()
    {
        $create = $this->fixture();
        $d = (new Definition(Closure::class))->setFactory([Closure::class, 'fromCallable']);
        foreach (['Shop\Page::load', ['Shop\Page', 'load'], ['\Shop\Page', 'load'], '\Shop\Page::load'] as $callback) {
            for ($i = 0; $i < 4; ++$i) {
                self::assertSame("return (\\Shop\\Page::load(...));\n", $create($d->setArguments([$callback]), 'return ('));
                self::assertSame('\current(...)', $create($d->setArguments(['current'])));
                self::assertSame("\\Shop\\f\xff(...)", $create($d->setArguments(["Shop\\f\xff"])));
            }
        }
    }

    public function testOverriddenArgumentIsReadAfterTheWholeList()
    {
        $create = $this->fixture();
        $d = new class(Closure::class, ['strval']) extends Definition {
            public array $reads = [];

            public function getArguments(): array
            {
                $this->reads[] = 'list';

                return parent::getArguments();
            }

            public function getArgument(int|string $index): mixed
            {
                $this->reads[] = $index;

                return 'intval';
            }
        };
        $d->setFactory([Closure::class, 'fromCallable']);
        for ($i = 0; $i < 4; ++$i) {
            $d->reads = [];
            self::assertSame('\intval(...)', $create($d));
            self::assertSame(['list', 0], $d->reads);
        }
    }

    public function testInvalidMethodAfterSuccessfulCalls()
    {
        $create = $this->fixture();
        $d = (new Definition(Closure::class, ['Shop\Page::load']))->setFactory([Closure::class, 'fromCallable']);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('\Shop\Page::load(...)', $create($d));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot dump definition because of invalid factory method (bad-name).');
        $create($d->setArguments(['Shop\Page::bad-name']));
    }

    public function testMissingCallableKeepsTheOriginalException()
    {
        $create = $this->fixture();
        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('The argument "0" doesn\'t exist in class "Closure".');
        $create((new Definition(Closure::class))->setFactory([Closure::class, 'fromCallable']));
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
