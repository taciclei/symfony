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
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Variable;

final class ServiceSetupTest extends TestCase
{
    public function testPropertiesKeepTheirKeysAndCurrentValues()
    {
        $emit = $this->emitter('addServiceProperties');
        $page = new Definition('Page');
        self::assertSame('', $emit($page));
        $page->setProperties(['tag' => 'sale', -1 => null, '00' => true]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("        \$item->tag = 'sale';\n        \$item->-1 = NULL;\n        \$item->00 = true;\n", $emit($page, 'item'));
        }
        $page->setProperties(['limit' => 5]);
        self::assertSame("        \$instance->limit = 5;\n", $emit($page));
    }

    public function testOnlyWithersAssignTheReceiver()
    {
        $emit = $this->emitter('addServiceMethodCalls');
        $page = (new Definition('Page'))->addMethodCall('withTag', ['name' => 'book'], true)->addMethodCall('start');
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("        \$item = \$item->withTag(name: 'book');\n        \$item->start();\n", $emit($page, 'item', 'page'));
        }
    }

    public function testLastWitherPublishesTheCircularInstance()
    {
        $emit = $this->emitter('addServiceMethodCalls');
        $page = (new Definition('Page'))->setPublic(true)->addMethodCall('copy', [], true)->addMethodCall('withPage', [3], true)->addMethodCall('start');
        self::assertSame("        \$instance = \$instance->copy();\n        \$container->services['book'] = \$instance = \$instance->withPage(3);\n        \$instance->start();\n", $emit($page, 'instance', 'book'));
        $dumper = (new ReflectionFunction($emit))->getClosureThis();
        self::assertTrue((new ReflectionProperty($dumper, 'sharesBeforeSetup'))->getValue($dumper));
    }

    public function testNestedOptionalReferencesKeepTheirGuards()
    {
        $emit = $this->emitter('addServiceMethodCalls');
        $page = (new Definition('Page'))->addMethodCall('set', [[new Reference('missing', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)]])
            ->addMethodCall('show', [new Reference('catalog', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)]);
        for ($i = 0; $i < 2; ++$i) {
            $code = $emit($page, 'item', null);
            self::assertStringContainsString("if (\$container->has('missing')) {\n            \$item->set(", $code);
            self::assertStringContainsString("if (isset(\$container->services['catalog'])) {\n            \$item->show(", $code);
        }
    }

    public function testDefinitionSubclassKeepsBothReadsOfMethodCalls()
    {
        $emit = $this->emitter('addServiceMethodCalls');
        $definition = new class extends Definition {
            public int $reads = 0;

            public function getMethodCalls(): array
            {
                return 1 === ++$this->reads ? [] : [['start', []]];
            }
        };
        self::assertSame("        \$item->start();\n", $emit($definition, 'item', null));
        self::assertSame(2, $definition->reads);
    }

    public function testConfiguratorChangesBetweenDumps()
    {
        $emit = $this->emitter('addServiceConfigurator');
        $page = (new Definition('Page'))->setConfigurator(['Shop\Setup', 'apply']);
        self::assertSame("        \\Shop\\Setup::apply(\$item);\n", $emit($page, 'item'));
        self::assertSame("        \\Shop\\Setup::apply(\$instance);\n", $emit($page));
        $page->setConfigurator([new Reference('service_container'), 'finish']);
        self::assertSame("        \$container->finish(\$item);\n", $emit($page, 'item'));
        $page->setConfigurator('setup');
        self::assertSame("        setup(\$item);\n", $emit($page, 'item'));
    }

    public function testConfiguratorFollowsTheMappedDefinition()
    {
        $emit = $this->emitter('addServiceConfigurator');
        $storage = new SplObjectStorage();
        $target = new Definition('Setup');
        $page = (new Definition('Page'))->setConfigurator([$target, 'finish']);
        $dumper = (new ReflectionFunction($emit))->getClosureThis();
        (new ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, $storage);
        foreach (['first', 'second'] as $name) {
            $storage[$target] = new Variable($name);
            self::assertSame("        \${$name}->finish(\$item);\n", $emit($page, 'item'));
        }
    }

    public function testThrowingReferenceIsEvaluatedOnlyOnce()
    {
        $emit = $this->emitter('addServiceProperties');
        $target = new class('catalog') extends Reference {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;
                throw new LogicException('stop');
            }
        };
        $page = (new Definition('Page'))->setProperties(['quantity' => 1, 'target' => $target]);
        try {
            $emit($page);
            self::fail('Missing reference exception.');
        } catch (LogicException $exception) {
            self::assertSame('stop', $exception->getMessage());
        }
        self::assertSame(1, $target->calls);
        self::assertSame("        \$instance->quantity = 2;\n", $emit($page->setProperties(['quantity' => 2])));
    }

    private function emitter(string $method): Closure
    {
        $builder = new ContainerBuilder();
        $builder->register('catalog', stdClass::class)->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return (new ReflectionMethod($dumper, $method))->getClosure($dumper);
    }
}
