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

final class SimpleRootsTest extends TestCase
{
    public function testLiveConstructorAndSetupDecisions()
    {
        [$page, $emit] = $this->fixture();
        $page->setArguments([['foo' => [1, 2]]]);
        $plain = "return \$container->services['page'] = new \\Shop\\Page(['foo' => [1, 2]]);";
        for ($i = 0; $i < 3; ++$i) {
            self::assertStringContainsString($plain, $emit());
            $page->setProperty('title', 'shop')->addMethodCall('setPrice', [15])->setConfigurator(['Shop\Setup', 'init']);
            self::assertStringContainsString(<<<'PHP'
                        $instance = new \Shop\Page(['foo' => [1, 2]]);

                        $instance->title = 'shop';
                        $instance->setPrice(15);
                        \Shop\Setup::init($instance);

                        return $container->services['page'] = $instance;
                PHP, $emit());
            $page->setProperties([])->setMethodCalls([])->setConfigurator(null);
        }
    }

    public function testWitherAndResetKeepTheirPositions()
    {
        [$page, $emit] = $this->fixture();
        $page->addTag('container.tracked_for_reset', ['method' => 'clear']);
        $reset = "\$container->trackForReset(\$instance, ['clear']);";
        self::assertStringContainsString("\$instance = new \\Shop\\Page();\n\n        ".$reset, $emit());
        $page->addMethodCall('withTitle', ['abc'], true);
        self::assertStringContainsString("\$instance = \$instance->withTitle('abc');\n\n        ".$reset, $emit());
        $page->clearTag('container.tracked_for_reset');
        self::assertStringNotContainsString('trackForReset', $emit());
    }

    public function testFactoriesPreserveStateAndNames()
    {
        [$page, $emit] = $this->fixture();
        $page->setFactory(['Shop\Catalog', 'load'])->setArguments(['index' => 3, 'flag' => false]);
        self::assertStringContainsString("return \$container->services['page'] = \\Shop\\Catalog::load(index: 3, flag: false);", $emit());
        $page->setShared(false);
        self::assertStringContainsString('return \Shop\Catalog::load(index: 3, flag: false);', $emit());
        $page->setFactory('make_page');
        self::assertStringContainsString('return \make_page(index: 3, flag: false);', $emit());
    }

    public function testReferencesAndInlineDefinitionsStillGenerateDependencies()
    {
        [$page, $emit] = $this->fixture();
        $page->setArguments([new Reference('catalog'), [new Definition('Shop\Item')]]);
        $code = $emit();
        self::assertStringContainsString("services['catalog']", $code);
        self::assertStringContainsString('new \Shop\Item()', $code);
        $page->setArguments([])->setProperty('catalog', new Reference('catalog'));
        self::assertStringContainsString("\$instance->catalog = (\$container->services['catalog']", $emit());
    }

    public function testLiveReferencesAreReadOnEachDump()
    {
        [$page, $emit] = $this->fixture();
        $price = 5;
        $page->setArguments([[&$price]]);
        self::assertStringContainsString('new \Shop\Page([5])', $emit());
        $price = 6;
        self::assertStringContainsString('new \Shop\Page([6])', $emit());
    }

    public function testGetterOverrideCanChangeTheSetup()
    {
        [$page, $emit] = $this->fixture();
        $custom = new class('Shop\Page') extends Definition {
            public bool $changed = false;

            public function getArguments(): array
            {
                if (!$this->changed) {
                    $this->changed = true;
                    $this->setProperty('price', 25);
                }

                return parent::getArguments();
            }
        };
        $custom->setPublic(true);
        self::assertStringContainsString('$instance->price = 25;', $emit($custom));
        self::assertTrue($custom->changed);
        self::assertStringNotContainsString('$instance->price', $emit($page));
    }

    private function fixture(): array
    {
        $builder = new ContainerBuilder();
        $builder->register('catalog', stdClass::class)->setPublic(true);
        $page = $builder->register('page', stdClass::class)->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => false]);
        $page->setClass('Shop\Page');
        $create = (new ReflectionMethod($dumper, 'addService'))->getClosure($dumper);

        return [$page, static fn (?Definition $service = null) => $create('page', $service ?? $page)[1]];
    }
}
