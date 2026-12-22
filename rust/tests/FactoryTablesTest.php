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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

final class FactoryTablesTest extends TestCase
{
    public function testHotMethodsAndDeprecatedAliasesReserveNamesBeforeFiles()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => false]);
        $cold = (new Definition())->setPublic(true);
        $hot = (clone $cold)->addTag('container.hot_path');
        $old = (clone $hot)->setDeprecated('shop', '1', '');
        $rows = ['A\Item' => $cold, 'B\Item' => $hot, 'C\Item' => $old, 'context' => (new Definition())->setSynthetic(true)];
        (new ReflectionProperty($builder, 'aliasDefinitions'))->setValue($builder, ['Legacy\Item' => (new Alias('B\Item'))->setDeprecated('shop', '1', '')]);

        $names = new ReflectionProperty($dumper, 'serviceIdToMethodNameMap');
        foreach ([false, true, false] as $inline) {
            (new ReflectionProperty($dumper, 'inlineFactories'))->setValue($dumper, $inline);
            $names->setValue($dumper, []);
            (new ReflectionProperty($dumper, 'usedMethodNames'))->setValue($dumper, ['getitemservice' => true]);
            $source = $this->start($dumper, $rows);
            $order = $inline ? ['A\Item', 'B\Item', 'C\Item', 'Legacy\Item'] : ['B\Item', 'Legacy\Item', 'A\Item', 'C\Item'];
            $expected = array_combine($order, ['getItem2Service', 'getItem3Service', 'getItem4Service', 'getItem5Service']);
            self::assertSame($expected, $names->getValue($dumper));
            self::assertStringContainsString("'context' => true,", $source);
            self::assertSame(!$inline, str_contains($source, '$this->fileMap = ['));
            foreach ($expected as $key => $value) {
                self::assertStringContainsString(var_export($key, true)." => '$value',", $source);
            }
            self::assertSame($source, $this->start($dumper, $rows));
        }
    }

    public function testAliasCanChangeAServiceBeforeTheFileMap()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => false]);
        $later = (new Definition())->setPublic(true);
        $alias = new class($later) extends Alias {
            public int $reads = 0;

            public function __construct(private Definition $later)
            {
                parent::__construct('other');
            }

            public function isDeprecated(): bool
            {
                ++$this->reads;
                $this->later->setPublic(false);

                return true;
            }
        };
        (new ReflectionProperty($builder, 'aliasDefinitions'))->setValue($builder, ['old' => $alias]);
        $source = $this->start($dumper, ['later' => $later]);
        self::assertSame(2, $alias->reads);
        self::assertStringContainsString("'old' => 'getOldService',", $source);
        self::assertStringNotContainsString('getLaterService', $source);
        self::assertStringNotContainsString('$this->fileMap = [', $source);
    }

    public function testExceptionLeavesOnlyEarlierReservationsVisible()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => false]);
        $first = (new Definition())->setPublic(true)->addTag('container.hot_path');
        $last = new class extends Definition {
            public function isPublic(): bool
            {
                throw new LogicException('Stop generation.');
            }
        };

        try {
            $this->start($dumper, ['first' => $first, 'last' => $last]);
            self::fail('Missing definition exception.');
        } catch (LogicException $e) {
            self::assertSame('Stop generation.', $e->getMessage());
            self::assertSame(['first' => 'getFirstService'], (new ReflectionProperty($dumper, 'serviceIdToMethodNameMap'))->getValue($dumper));
        }
    }

    private function start(PhpDumper $dumper, array $rows): string
    {
        (new ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, $rows);
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, true);

        return (new ReflectionMethod($dumper, 'startClass'))->invoke($dumper, 'Shop', 'Container', false);
    }
}
