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

final class CircularServicesTest extends TestCase
{
    public function testOnlyTheLastWitherPublishesTheInstance()
    {
        [$emit, $published] = $this->renderer();
        $definition = (new Definition())->setPublic(true)
            ->addMethodCall('withFirst', [1], true)
            ->addMethodCall('load', [])
            ->addMethodCall('withNext', ['value' => 2], true)
            ->addMethodCall('finish', [true]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("        \$instance = \$instance->withFirst(1);\n        \$instance->load();\n        \$container->services['page'] = \$instance = \$instance->withNext(value: 2);\n        \$instance->finish(true);\n", $emit($definition, 'instance', 'page'));
            self::assertTrue($published());
        }
    }

    public function testSlotTracksTheCurrentVisibilityAndId()
    {
        [$emit] = $this->renderer();
        $definition = (new Definition())->addMethodCall('replace', [], true);
        foreach ([false, true, false] as $i => $public) {
            $definition->setPublic($public);
            $scope = $public ? 'services' : 'privates';
            self::assertSame("        \$container->{$scope}['shop\\'s\\\\$i'] = \$instance = \$instance->replace();\n", $emit($definition, 'instance', "shop's\\$i"));
        }
    }

    public function testSettersKeepEarlierPublicationState()
    {
        [$emit, $published] = $this->renderer();
        $plain = (new Definition())->addMethodCall('load', [1]);
        $code = "        \$instance->load(1);\n";
        self::assertSame($code, $emit($plain, 'instance', 'page'));
        self::assertFalse($published());
        $emit((new Definition())->addMethodCall('withId', [1], true), 'instance', 'page');
        self::assertTrue($published());
        self::assertSame($code, $emit($plain, 'instance', 'page'));
        self::assertTrue($published());
    }

    public function testLocalAndUnsharedWithersDoNotPublish()
    {
        [$emit, $published] = $this->renderer();
        $definition = (new Definition())->addMethodCall('copy', [], true);
        self::assertSame("        \$child = \$child->copy();\n", $emit($definition, 'child', 'page'));
        self::assertSame("        \$instance = \$instance->copy();\n", $emit($definition, 'instance', null));
        self::assertFalse($published());
    }

    public function testOptionalSetterKeepsItsConditionAfterPublication()
    {
        [$emit, $published] = $this->renderer();
        $definition = (new Definition())->setPublic(true)
            ->addMethodCall('copy', [], true)
            ->addMethodCall('attach', [new Reference('tenant', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)]);
        $code = $emit($definition, 'instance', 'page');
        self::assertStringContainsString("\$container->services['page'] = \$instance = \$instance->copy();\n        if (isset(\$container->services['tenant']))", $code);
        self::assertStringContainsString('$instance->attach(', $code);
        self::assertTrue($published());
    }

    public function testCustomDefinitionRetainsGetterOrder()
    {
        [$emit] = $this->renderer();
        $definition = new class extends Definition {
            public array $log = [];

            public function getMethodCalls(): array
            {
                $this->log[] = 'calls';

                return [['withId', [], true]];
            }

            public function isPublic(): bool
            {
                $this->log[] = 'visibility';

                return true;
            }
        };
        self::assertSame("        \$container->services['a'] = \$instance = \$instance->withId();\n", $emit($definition, 'instance', 'a'));
        self::assertSame(['calls', 'calls', 'visibility'], $definition->log);
    }

    public function testArgumentFailurePrecedesPublication()
    {
        [$emit, $published] = $this->renderer();
        $ref = new class('custom') extends Reference {
            public function __toString(): string
            {
                throw new LogicException('Missing argument.');
            }
        };
        $definition = (new Definition())->addMethodCall('withId', [$ref], true);
        try {
            $emit($definition, 'instance', 'page');
            self::fail('Expected the reference callback to throw.');
        } catch (LogicException $e) {
            self::assertSame('Missing argument.', $e->getMessage());
        }
        self::assertFalse($published());
    }

    public function testNewlineInIdUsesTheDumperExport()
    {
        [$emit] = $this->renderer();
        $definition = (new Definition())->addMethodCall('copy', [], true);
        self::assertSame("        \$container->privates['line'.\"\\n\".'break'] = \$instance = \$instance->copy();\n", $emit($definition, 'instance', "line\nbreak"));
    }

    private function renderer(): array
    {
        $builder = new ContainerBuilder();
        $builder->register('tenant', stdClass::class)->setPublic(true)->setSynthetic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);
        $published = new ReflectionProperty($dumper, 'sharesBeforeSetup');

        return [(new ReflectionMethod($dumper, 'addServiceMethodCalls'))->getClosure($dumper), static fn () => $published->getValue($dumper)];
    }
}
