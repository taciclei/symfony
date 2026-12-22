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

final class UnsharedFactoriesTest extends TestCase
{
    public function testPublicAndPrivateFactories()
    {
        $emit = $this->emitter();
        $page = (new Definition(stdClass::class))->setShared(false)->setPublic(true);
        $public = "\$container->factories['page']";
        $private = "\$container->factories['service_container']['page']";
        self::assertSame(2, substr_count($emit('page', $page), $public));
        $page->setPublic(false);
        self::assertSame(2, substr_count($emit('page', $page), $private));
        $page->setPublic(true);
        self::assertSame(2, substr_count($emit('page', $page), $public));
    }

    public function testQuotedKeys()
    {
        $emit = $this->emitter();
        $page = (new Definition(stdClass::class))->setShared(false)->setPublic(true);
        foreach (['0', '00', 'a%b', 'a$foo', "a'b", 'a\\b', "a\0b", "\xFF", str_repeat('x', 4097)] as $id) {
            self::assertSame(2, substr_count($emit($id, $page), '$container->factories['.var_export($id, true).']'));
        }
    }

    public function testMultilineIdentifier()
    {
        $emit = $this->emitter();
        $page = (new Definition(stdClass::class))->setShared(false)->setPublic(true);
        self::assertSame(2, substr_count($emit("a\nb", $page), "\$container->factories['a'.\"\\n\".'b']"));
    }

    public function testSetupRunsInsideClosure()
    {
        $page = (new Definition(stdClass::class))->setShared(false)->setProperty('price', 7);
        $code = ($this->emitter())('page', $page);
        self::assertStringContainsString(" = function (\$container) {\n            \$instance = new \\stdClass();", $code);
        self::assertStringContainsString("\n            \$instance->price = 7;\n\n            return \$instance;\n        };\n", $code);
        self::assertStringContainsString("        return \$container->factories['service_container']['page'](\$container);", $code);
    }

    public function testSharingCanChange()
    {
        $emit = $this->emitter();
        $page = (new Definition(stdClass::class))->setShared(false)->setPublic(true);
        self::assertStringContainsString('->factories[', $emit('page', $page));
        $page->setShared(true);
        self::assertStringNotContainsString('->factories[', $emit('page', $page));
    }

    public function testCustomVisibility()
    {
        $page = new class(stdClass::class) extends Definition {
            public function isPublic(): bool
            {
                return true;
            }
        };
        $page->setShared(false);
        self::assertSame(2, substr_count(($this->emitter())('page', $page), "\$container->factories['page']"));
    }

    public function testProxyUsesItsOwnFactory()
    {
        $emit = $this->emitter();
        $page = (new Definition(stdClass::class))->setShared(false)->setPublic(true)->setLazy(true);
        self::assertStringContainsString("\$container->factories['page'] ??= fn () => self::getPageService(\$container);", $emit('page', $page));
        $page->setPublic(false);
        self::assertStringContainsString("\$container->factories['service_container']['page'] ??= self::getPageService(...);", $emit('page', $page));
    }

    public function testCustomLazyGetterCanThrow()
    {
        $emit = $this->emitter();
        $page = new class(stdClass::class) extends Definition {
            public function isLazy(): bool
            {
                throw new LogicException('Lazy check failed.');
            }
        };
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Lazy check failed.');
        $emit('page', $page->setShared(false));
    }

    private function emitter(): Closure
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['class' => 'CompiledShop', 'build_time' => 1234567890]);
        $definitions = new ReflectionProperty(ContainerBuilder::class, 'definitions');
        $method = new ReflectionMethod($dumper, 'addService');

        return static function (string $id, Definition $definition) use ($definitions, $builder, $method, $dumper): string {
            $definitions->setValue($builder, [$id => $definition]);

            return $method->invoke($dumper, $id, $definition)[1];
        };
    }
}
