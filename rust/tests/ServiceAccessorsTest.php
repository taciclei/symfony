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
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

final class ServiceAccessorsTest extends TestCase
{
    public function testVisibilityChangesAfterLookup()
    {
        $definition = (new Definition())->setPublic(true);
        $read = $this->reader(['page' => $definition]);
        self::assertSame("\$container->services['page']", $read('page'));
        $definition->setPublic(false);
        self::assertSame("\$container->privates['page']", $read('page'));
        $definition->setPublic(true);
        self::assertSame("\$container->services['page']", $read('page'));
    }

    public function testNumericKeys()
    {
        $read = $this->reader([0 => new Definition(), '00' => (new Definition())->setPublic(true), -5 => new Definition()]);
        self::assertSame("\$container->privates['0']", $read('0'));
        self::assertSame("\$container->services['00']", $read('00'));
        self::assertSame("\$container->privates['-5']", $read('-5'));
    }

    public function testQuotesAndBinaryBytes()
    {
        foreach (['', "a'b", 'a\\b', "\xFF\r", 'a$foo', "a\0b"] as $id) {
            $read = $this->reader([$id => new Definition()]);
            self::assertSame('$container->privates['.var_export($id, true).']', $read($id));
        }
    }

    public function testMultilineExport()
    {
        $read = $this->reader(["a\nb" => new Definition()]);
        self::assertSame("\$container->privates['a'.\"\\n\".'b']", $read("a\nb"));
    }

    public function testLongNames()
    {
        foreach ([4095, 4096, 4097] as $size) {
            $id = str_repeat("'", $size);
            $read = $this->reader([$id => new Definition()]);
            self::assertSame('$container->privates['.var_export($id, true).']', $read($id));
        }
    }

    public function testMissingDefinition()
    {
        $read = $this->reader(['page' => new Definition()]);
        $read('page');
        $this->expectException(ServiceNotFoundException::class);
        $read('missing');
    }

    public function testCustomVisibilityIsReadEveryTime()
    {
        $definition = new class extends Definition {
            public int $calls = 0;

            public function isPublic(): bool
            {
                return 1 === ++$this->calls;
            }
        };
        $read = $this->reader(['page' => $definition]);
        self::assertSame("\$container->services['page']", $read('page'));
        self::assertSame("\$container->privates['page']", $read('page'));
        self::assertSame(2, $definition->calls);
    }

    public function testCustomBuilderCanThrowBetweenReads()
    {
        $builder = new class extends ContainerBuilder {
            public ?Throwable $failure = null;

            public function getDefinition(string $id): Definition
            {
                if (null !== $this->failure) {
                    throw $this->failure;
                }

                return parent::getDefinition($id);
            }
        };
        $read = $this->reader(['page' => new Definition()], $builder);
        self::assertSame("\$container->privates['page']", $read('page'));
        $builder->failure = new LogicException('Unexpected access.');
        try {
            $read('page');
            self::fail('The getter was bypassed.');
        } catch (LogicException $e) {
            self::assertSame($builder->failure, $e);
        }
        $builder->failure = null;
        self::assertSame("\$container->privates['page']", $read('page'));
    }

    private function reader(array $definitions, ?ContainerBuilder $builder = null): Closure
    {
        $builder ??= new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        (new ReflectionProperty(ContainerBuilder::class, 'definitions'))->setValue($builder, $definitions);
        $method = new ReflectionMethod($dumper, 'getServiceAccessor');

        return static fn (string $id) => $method->invoke($dumper, $id);
    }
}
