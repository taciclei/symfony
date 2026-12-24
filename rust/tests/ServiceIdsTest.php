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

final class ServiceIdsTest extends TestCase
{
    public function testOnlyExternalServicesHaveSyntheticRows()
    {
        $external = (new Definition())->setSynthetic(true);
        $map = [
            'second' => $external,
            'service_container' => $external,
            'local' => (new Definition())->setPublic(true),
            'first' => (new Definition())->setPublic(false)->setSynthetic(true),
        ];
        self::assertSame($this->syntheticSource(['second', 'first']), $this->synthetic($map));
        $external->setSynthetic(false);
        self::assertSame($this->syntheticSource(['first']), $this->synthetic($map));
    }

    public function testSyntheticIdentifiersUsePhpExports()
    {
        $ids = ["a'b", 'Shop\\Item', 'Page$', "a\xff", 17, "a\0b"];
        self::assertSame($this->syntheticSource($ids), $this->synthetic(array_fill_keys($ids, (new Definition())->setSynthetic(true))));
        self::assertStringContainsString(<<<'PHP'
            'first'."\n".'second' => true,
            PHP, $this->synthetic(["first\nsecond" => (new Definition())->setSynthetic(true)]));
    }

    public function testSyntheticCallbackCanChangeALaterDefinition()
    {
        $next = new Definition();
        $custom = new class($next) extends Definition {
            public function __construct(private Definition $target)
            {
            }

            public function isSynthetic(): bool
            {
                $this->target->setSynthetic(true);

                return false;
            }
        };
        self::assertSame($this->syntheticSource(['next']), $this->synthetic(['service_container' => $custom, 'next' => $next]));
    }

    public function testNoExternalEntries()
    {
        self::assertSame('', $this->synthetic([]));
        self::assertSame('', $this->synthetic(['service_container' => (new Definition())->setSynthetic(true), 'regular' => new Definition()]));
    }

    public function testPrivateAndRemovedServicesShareOneSortedMap()
    {
        $builder = $this->builder();
        $builder->removed = ['z' => true, 'old' => false, 'account' => true];
        $builder->provided = ['item' => new Definition(), 'account' => new Definition(), 'cart' => (new Definition())->setPublic(true), '.internal' => new Definition()];
        $source = $this->removed($builder);
        self::assertStringContainsString($this->entries(['account', 'item', 'old', 'z']), $source);
        self::assertSame(4, substr_count($source, ' => true,'));
        self::assertSame(['z' => true, 'old' => false, 'account' => true], $builder->removed);
        self::assertStringContainsString(".'removed-ids.php'", $this->removed($builder, true));
    }

    public function testOnlyAnonymousRemovedIdsAreFilteredFromInlineCode()
    {
        $builder = $this->builder();
        $builder->removed = ['.12_shop~ABC_123' => true, '.1_a~abcdefg' => true];
        $source = $this->removed($builder);
        self::assertStringContainsString('function getRemovedIds()', $source);
        self::assertStringNotContainsString(' => true,', $source);
        $builder->removed += ['.12_shop~ABC_12' => true, '.private' => true, '5' => true, "old'item" => true];
        $source = $this->removed($builder);
        self::assertSame(4, substr_count($source, ' => true,'));
        self::assertStringContainsString("'old\\'item' => true,", $source);
        self::assertStringContainsString(' 5 => true,', $source);
        self::assertStringContainsString("'.private' => true,", $source);
    }

    public function testSplitCacheKeepsAnonymousRemovedIdsInTheSeparateFile()
    {
        $builder = $this->builder();
        $builder->removed = ['z' => true, '.12_shop~ABC_123' => true];
        $files = (new PhpDumper($builder))->dump(['as_files' => true, 'class' => 'ExternalServices']);
        $namespace = $source = '';
        foreach ($files as $name => $code) {
            if (str_ends_with($name, '/removed-ids.php')) {
                $namespace = dirname($name);
                $source = $code;
            }
        }
        self::assertNotSame('', $namespace);
        self::assertSame("<?php\n\nnamespace $namespace;\n\nreturn [\n    '.12_shop~ABC_123' => true,\n    'z' => true,\n];\n", $source);
    }

    public function testNoRemovedEntries()
    {
        $builder = $this->builder();
        $builder->provided = ['.hidden' => new Definition(), 'visible' => (new Definition())->setPublic(true)];
        self::assertSame('', $this->removed($builder));
        self::assertSame('', $this->removed($builder, true));
    }

    public function testVisibilityIsReadInOrderEvenForInternalNames()
    {
        $builder = $this->builder();
        $next = (new Definition())->setPublic(true);
        $builder->provided = [
            '.custom' => new class($next) extends Definition {
                public function __construct(private Definition $target)
                {
                }

                public function isPublic(): bool
                {
                    $this->target->setPublic(false);

                    return false;
                }
            },
            'next' => $next,
        ];
        self::assertStringContainsString($this->entries(['next']), $this->removed($builder));
    }

    public function testPrivateServiceUpdatesAnExistingReference()
    {
        $builder = $this->builder();
        $flag = false;
        $builder->removed = ['item' => &$flag];
        $builder->provided = ['item' => new Definition()];
        self::assertStringContainsString($this->entries(['item']), $this->removed($builder));
        self::assertTrue($flag);
    }

    private function synthetic(array $definitions): string
    {
        $dumper = new PhpDumper($this->builder());
        (new ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, $definitions);

        return (new ReflectionMethod($dumper, 'addSyntheticIds'))->invoke($dumper);
    }

    private function removed(ContainerBuilder $builder, bool $split = false): string
    {
        $dumper = new PhpDumper($builder);
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, $split);

        return (new ReflectionMethod($dumper, 'addRemovedIds'))->invoke($dumper);
    }

    private function entries(array $ids): string
    {
        $rows = '';
        foreach ($ids as $id) {
            $rows .= '            '.var_export($id, true)." => true,\n";
        }

        return $rows;
    }

    private function syntheticSource(array $ids): string
    {
        return "        \$this->syntheticIds = [\n".$this->entries($ids)."        ];\n";
    }

    private function builder(): ServiceIdsBuilder
    {
        $builder = new ServiceIdsBuilder();
        $builder->compile();

        return $builder;
    }
}

class ServiceIdsBuilder extends ContainerBuilder
{
    public ?array $provided = null;
    public ?array $removed = null;

    public function getDefinitions(): array
    {
        return $this->provided ?? parent::getDefinitions();
    }

    public function getRemovedIds(): array
    {
        return $this->removed ?? parent::getRemovedIds();
    }
}
