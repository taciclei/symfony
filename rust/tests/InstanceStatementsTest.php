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
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

final class InstanceStatementsTest extends TestCase
{
    public function testPrefixBytesAndNamedArguments()
    {
        $emit = $this->emitter();
        $definition = new Definition('Shop\Page', ['quantity' => 3, 'active' => false]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('new \Shop\Page(quantity: 3, active: false)', $emit($definition));
            self::assertSame('0new \Shop\Page(quantity: 3, active: false)', $emit($definition, '0'));
            self::assertSame(")return ((\xff(new \\Shop\\Page(quantity: 3, active: false)));\n", $emit($definition, ")return ((\xff("));
        }
    }

    public function testInvalidRepeatKeepsThePhpException()
    {
        $emit = $this->emitter();
        $definition = new Definition('Shop\Page');
        $emit($definition, 'return ');
        $emit($definition, 'return ');
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('str_repeat');
        $emit($definition, ')');
    }

    public function testLiveFactoryAndReorderedArguments()
    {
        $emit = $this->emitter();
        $definition = (new Definition('Shop\Page'))->setFactory(['Shop\Store', 'first']);
        self::assertSame('\Shop\Store::first()', $emit($definition));
        $definition->setArguments([3 => 7, 'pick' => 9]);
        self::assertSame('\Shop\Store::first(7, pick: 9)', $emit($definition));
        $definition->setFactory(['Shop\Store', 'last'])->setArguments(['pick' => 5, 'size' => 10]);
        self::assertSame("return (\\Shop\\Store::last(pick: 5, size: 10));\n", $emit($definition, 'return ('));
        $definition->setFactory(null);
        self::assertSame('new \Shop\Page(pick: 5, size: 10)', $emit($definition));
        $definition->setFactory(['Shop\Store', 'broken-method']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid factory method');
        $emit($definition);
    }

    public function testArgumentCallbackReplacesTheFactoryBeforeSelection()
    {
        $emit = $this->emitter();
        $definition = new Definition('Shop\Page', [true]);
        $emit($definition);
        $emit($definition);
        $argument = new class($definition) extends ServiceClosureArgument {
            public int $reads = 0;

            public function __construct(private Definition $owner)
            {
                parent::__construct(42);
            }

            public function getValues(): array
            {
                ++$this->reads;
                $this->owner->setFactory(['Shop\Store', 'refresh']);

                return parent::getValues();
            }
        };
        $definition->setArguments([$argument]);
        self::assertSame('\Shop\Store::refresh(fn () => 42)', $emit($definition));
        self::assertSame(1, $argument->reads);
        $definition->setArguments([]);
        self::assertSame('\Shop\Store::refresh()', $emit($definition));
    }

    public function testCustomDefinitionAndGhostRemainObservable()
    {
        $emit = $this->emitter();
        $definition = new class(stdClass::class) extends Definition {
            public array $events = [];

            public function getClass(): ?string
            {
                $this->events[] = 'class';

                return parent::getClass();
            }

            public function getArguments(): array
            {
                $this->events[] = 'arguments';

                return [];
            }

            public function getFactory(): string|array|null
            {
                $this->events[] = 'factory';

                return null;
            }
        };
        self::assertSame('new \stdClass()', $emit($definition));
        self::assertSame(['class', 'arguments', 'factory', 'class'], $definition->events);
        self::assertSame("return \$lazyLoad;\n", $emit(new Definition(stdClass::class), 'return ', 'item', true));
    }

    public function testExportCacheAndReferencesStayLive()
    {
        $emit = $this->emitter();
        $name = 'Alice';
        $definition = new Definition('Shop\Page', [&$name]);
        self::assertSame("new \\Shop\\Page('Alice')", $emit($definition));
        $name = 'Bob';
        self::assertSame("new \\Shop\\Page('Bob')", $emit($definition));
        $definition->setArguments([[3, 2, 1]]);
        self::assertSame("new \\Shop\\Page(\$container->parameters['sizes'])", $emit($definition));
        $definition->setArguments([false]);
        self::assertSame('new \Shop\Page(false)', $emit($definition));
    }

    private function emitter(): Closure
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('sizes', [3, 2, 1]);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
    }
}
