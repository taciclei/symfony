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
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class ServiceCallsTest extends TestCase
{
    public function testAliasesPreserveTheResolvedId()
    {
        $call = $this->emitter($builder);
        $builder->setAlias('alias', 'store');
        $builder->setAlias('store', 'catalog');
        $builder->setAlias('kernel', 'service_container');

        self::assertSame('$container', $call('kernel', new Reference('kernel', 4)));
        self::assertSame("(\$container->services['catalog'] ??= new \\stdClass())", $call('alias'));
        $builder->setAlias('store', 'page');
        self::assertSame("(\$container->services['page'] ?? self::getPageService(\$container))", $call('alias'));
    }

    public function testMissingAndSyntheticServicesUseDifferentModes()
    {
        $call = $this->emitter();
        self::assertSame('null', $call('missing', new Reference('missing', 4)));
        self::assertSame("(\$container->services['missing'] ?? \$container->get('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE))", $call('missing', new Reference('missing', 3)));
        self::assertSame("(\$container->services['main'] ?? \$container->get('main', 4))", $call('main', new TypedReference('main', 'App', 4)));
        self::assertSame("(\$container->services['main'] ?? \$container->get('main'))", $call('main'));
    }

    public function testUninitializedReferencesOnlyReadSharedServices()
    {
        $call = $this->emitter($builder, $dumper);
        $reference = new Reference('page', 4);
        $definition = $builder->getDefinition('page');
        self::assertSame("(\$container->services['page'] ?? null)", $call('page', $reference));
        $definition->setPublic(false);
        self::assertSame("(\$container->privates['page'] ?? null)", $call('page', $reference));
        $definition->setShared(false);
        self::assertSame('null', $call('page', $reference));
        $definition->setShared(true);
        (new ReflectionProperty($dumper, 'singleUsePrivateIds'))->setValue($dumper, ['page' => 'page']);
        self::assertSame('null', $call('page', $reference));
    }

    public function testFactoryLifetimeAndVisibility()
    {
        $call = $this->emitter($builder, $dumper);
        $page = $builder->getDefinition('page')->setShared(false);
        self::assertSame("(isset(\$container->factories['page']) ? \$container->factories['page'](\$container) : self::getPageService(\$container))", $call('page'));
        $page->setPublic(false);
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, true);
        self::assertSame("(isset(\$container->factories['service_container']['page']) ? \$container->factories['service_container']['page'](\$container) : \$container->load('getPageService'))", $call('page'));
        $page->setShared(true);
        self::assertSame("(\$container->privates['page'] ?? \$container->load('getPageService'))", $call('page'));
    }

    public function testHotMethodsAndDeprecatedServices()
    {
        $call = $this->emitter($builder, $dumper);
        (new ReflectionProperty($dumper, 'hotPathTag'))->setValue($dumper, 'app.hot');
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, true);
        $page = $builder->getDefinition('page')->addTag('app.hot');
        self::assertSame("(\$container->services['page'] ?? self::getPageService(\$container))", $call('page'));
        $page->setDeprecated('test/package', '1.0', '');
        self::assertSame("(\$container->services['page'] ?? \$container->load('getPageService'))", $call('page'));
        (new ReflectionProperty($dumper, 'inlineFactories'))->setValue($dumper, true);
        self::assertSame("(\$container->services['page'] ?? self::getPageService(\$container))", $call('page'));
    }

    public function testUncachedMethodNamesAreReservedOnce()
    {
        $call = $this->emitter($builder, $dumper);
        $names = new ReflectionProperty($dumper, 'serviceIdToMethodNameMap');
        $names->setValue($dumper, []);
        (new ReflectionProperty($dumper, 'usedMethodNames'))->setValue($dumper, ['getpageservice' => true]);
        $expected = "(\$container->services['page'] ?? self::getPage2Service(\$container))";
        self::assertSame($expected, $call('page'));
        self::assertSame($expected, $call('page'));
        self::assertSame(['page' => 'getPage2Service'], $names->getValue($dumper));
    }

    public function testReferenceOverridesKeepTheOriginalCallOrder()
    {
        $call = $this->emitter();
        $reference = new class('missing') extends Reference {
            public int $calls = 0;

            public function getInvalidBehavior(): int
            {
                return ++$this->calls;
            }
        };

        self::assertSame('$container', $call('service_container', $reference));
        self::assertSame(0, $reference->calls);
        self::assertSame("(\$container->services['missing'] ?? \$container->get('missing', ContainerInterface::NULL_ON_INVALID_REFERENCE))", $call('missing', $reference));
        self::assertSame(2, $reference->calls);
        self::assertSame("(\$container->services['main'] ?? \$container->get('main', 3))", $call('main', $reference));
    }

    public function testMissingIdsAreExportedAsBytes()
    {
        $call = $this->emitter();
        foreach (['0', '00', '-1', "item'\xff\\", "row\0a", "line\nbreak"] as $name) {
            $id = implode('."\n".', array_map(static fn ($part) => var_export($part, true), explode("\n", $name)));
            self::assertSame("(\$container->services[$id] ?? \$container->get($id))", $call($name));
        }
    }

    private function emitter(?ContainerBuilder &$builder = null, ?PhpDumper &$dumper = null): Closure
    {
        $builder = new ContainerBuilder();
        $builder->register('catalog', stdClass::class)->setPublic(true);
        $builder->register('page', stdClass::class)->setPublic(true)->setProperty('count', 2);
        $builder->register('main', stdClass::class)->setSynthetic(true)->setPublic(true);
        $builder->compile();

        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return (new ReflectionMethod($dumper, 'getServiceCall'))->getClosure($dumper);
    }
}
