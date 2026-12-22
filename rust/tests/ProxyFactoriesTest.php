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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\LazyServiceDumper;

final class ProxyFactoriesTest extends TestCase
{
    public function testSharedGhostUsesTheCurrentVisibilityAndExactExport()
    {
        $dumper = new LazyServiceDumper();
        $definition = new Definition('\\'.ProxyCatalog::class);
        $factory = 'self::make($container, $proxy)';
        foreach (['item', "it'\0s\\\n\xff", str_repeat('x', 4096), str_repeat('x', 4097)] as $id) {
            foreach ([true, false] as $public) {
                $definition->setPublic($public);
                $slot = '$container->'.($public ? 'services' : 'privates').'['.var_export($id, true).']';
                $expected = "        if (true === \$lazyLoad) {\n            return $slot = new \\ReflectionClass('ProxyCatalog')->newLazyGhost(static function (\$proxy) use (\$container) { $factory; });\n        }\n\n";
                self::assertSame($expected, $dumper->getProxyFactoryCode($definition, $id, $factory));
            }
        }
    }

    public function testUnsharedProxyDistinguishesAnAliasFromALeadingBackslash()
    {
        $dumper = new LazyServiceDumper();
        $definition = (new Definition())->setShared(false);
        foreach (['ProxyCatalog', '\ProxyCatalog', 'proxycatalog', 'ProxyCatalog'] as $name) {
            $definition->setClass($name);
            $source = $dumper->getProxyFactoryCode($definition, 'catalog', 'self::make()');
            self::assertStringNotContainsString('$container->services', $source);
            self::assertStringNotContainsString('$container->privates', $source);
            self::assertStringContainsString('proxycatalog' === $name ? "createProxy('ProxyCatalog'" : '->newLazyProxy(', $source);
        }
    }

    public function testGeneratedNamesFollowTheSaltAndOrderedTags()
    {
        $definition = new Definition(ProxyCatalog::class);
        foreach (['A', "salt\0b", ''] as $salt) {
            $dumper = new LazyServiceDumper($salt);
            foreach ([['One'], ['One', 'Two'], ['Two', 'One'], ['Two', 'One', 'Three']] as $names) {
                $definition->clearTag('proxy');
                foreach ($names as $name) {
                    $definition->addTag('proxy', ['interface' => $name]);
                }
                $class = $dumper->getProxyClass($definition, false);
                $source = $dumper->getProxyFactoryCode($definition, 'id', 'self::make()');
                self::assertStringContainsString("createProxy('$class', static fn () => \\$class::createLazyProxy(", $source);
            }
        }
    }

    public function testSerializationCanChangeTheDefinitionBetweenCalls()
    {
        $dumper = new LazyServiceDumper();
        $definition = new Definition(ProxyCatalog::class);
        $tag = new ProxyTag($definition);
        $definition->addTag('proxy', ['interface' => $tag]);
        self::assertStringContainsString('$container->privates', $dumper->getProxyFactoryCode($definition, 'id', 'make()'));
        self::assertStringContainsString('$container->services', $dumper->getProxyFactoryCode($definition, 'id', 'make()'));
        self::assertSame(1, $tag->calls);
    }

    public function testAutoloadRunsAfterTheSlotWasSelected()
    {
        $name = 'SymfonyRust\ProxyFactories\Unknown';
        $definition = new Definition($name);
        $called = [];
        $loader = static function ($class) use ($definition, $name, &$called) {
            if ($class === $name) {
                $called[] = $class;
                $definition->setPublic(true);
                throw new LogicException('Autoload stopped.');
            }
        };
        spl_autoload_register($loader, true, true);
        try {
            (new LazyServiceDumper())->getProxyFactoryCode($definition, 'id', 'make()');
            self::fail('Expected an autoload exception.');
        } catch (LogicException $e) {
            self::assertSame('Autoload stopped.', $e->getMessage());
            self::assertSame([$name], $called);
            self::assertTrue($definition->isPublic());
        } finally {
            spl_autoload_unregister($loader);
        }
    }
}

final class ProxyCatalog
{
}

final class ProxyTag
{
    public int $calls = 0;

    public function __construct(private Definition $definition)
    {
    }

    public function __serialize(): array
    {
        ++$this->calls;
        $this->definition->setPublic(true)->clearTag('proxy');

        return [];
    }
}
