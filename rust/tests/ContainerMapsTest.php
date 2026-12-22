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
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

final class ContainerMapsTest extends TestCase
{
    public function testEmptyMapKeepsItsLeadingBlankLine()
    {
        self::assertSame("\n        \$this->aliases = [];\n", $this->render([]));
    }

    public function testAliasChainsEndAtTheActualService()
    {
        $aliases = [
            'z.last' => new Alias('b.middle'),
            'b.middle' => new Alias('a.first'),
            'a.first' => new Alias('final'),
        ];
        self::assertSame($this->source(['a.first' => 'final', 'b.middle' => 'final', 'z.last' => 'final']), $this->render($aliases));
        self::assertSame(['z.last', 'b.middle', 'a.first'], array_keys($aliases));
    }

    public function testDeprecatedLinksRemainTraversable()
    {
        $aliases = [
            'z.top' => new Alias('a.legacy'),
            'a.legacy' => (new Alias('final'))->setDeprecated('app', '1', ''),
        ];
        self::assertSame($this->source(['z.top' => 'final']), $this->render($aliases));
        unset($aliases['z.top']);
        self::assertSame($this->source([]), $this->render($aliases));
    }

    public function testQuotedAndNonAsciiIdentifiersKeepTheirBytes()
    {
        $entries = ['app\\controller' => 'App\\Http\\Controller', "app'page" => "store'front", "\xff" => "\x80\\Name"];
        ksort($entries);
        self::assertSame($this->source($entries), $this->render(array_map(static fn ($id) => new Alias($id), $entries)));
    }

    public function testNumericAliasKeysFollowPhpConversion()
    {
        $aliases = ['top' => new Alias('12'), 12 => new Alias('012'), '012' => new Alias('service')];
        self::assertSame($this->source([12 => 'service', '012' => 'service', 'top' => 'service']), $this->render($aliases));
    }

    public function testSpecialStringExport()
    {
        self::assertSame("        \$this->aliases = [\n            'name' => 'first'.\"\\n\".'second',\n        ];\n", $this->render(['name' => new Alias("first\nsecond")]));
        self::assertSame($this->source(['name' => "a\0b"]), $this->render(['name' => new Alias("a\0b")]));
    }

    public function testOneAliasCanBeUsedInMultiplePositions()
    {
        $same = new Alias('final');
        self::assertSame($this->source(['a' => 'final', 'b' => 'final', 'c' => 'final']), $this->render(['c' => new Alias('a'), 'a' => $same, 'b' => $same]));
    }

    public function testDeepChainKeepsTheLastId()
    {
        $aliases = $entries = [];
        for ($i = 0; $i < 150; ++$i) {
            $aliases['item'.$i] = new Alias('item'.($i + 1));
            $entries['item'.$i] = 'item150';
        }
        ksort($entries);
        self::assertSame($this->source($entries), $this->render($aliases));
    }

    public function testCustomAliasCanChangeItsDestinationBetweenReads()
    {
        $alias = new class('initial') extends Alias {
            public array $log = [];

            public function isDeprecated(): bool
            {
                $this->log[] = 'check';

                return false;
            }

            public function __toString(): string
            {
                $this->log[] = 'read';

                return 'target'.count($this->log);
            }
        };
        self::assertSame($this->source(['a' => 'target1', 'b' => 'target3']), $this->render(['b' => $alias, 'a' => new Alias('b')]));
        self::assertSame(['read', 'check', 'read'], $alias->log);
    }

    public function testThrowingAliasStopsBeforeTheNextRead()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('First alias stopped.');
        $this->render(['a' => new class('hidden') extends Alias {
            public function __toString(): string
            {
                throw new LogicException('First alias stopped.');
            }
        }, 'b' => new class('last') extends Alias {
            public function isDeprecated(): bool
            {
                throw new LogicException('Late alias reached.');
            }
        }]);
    }

    private function render(array $aliases): string
    {
        $builder = new class extends ContainerBuilder {
            public array $provided = [];

            public function getAliases(): array
            {
                return $this->provided;
            }
        };
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $builder->provided = $aliases;

        return (new ReflectionMethod($dumper, 'addAliases'))->invoke($dumper);
    }

    private function source(array $pairs): string
    {
        $code = "        \$this->aliases = [\n";
        foreach ($pairs as $key => $value) {
            $code .= '            '.var_export($key, true).' => '.var_export($value, true).",\n";
        }

        return $code."        ];\n";
    }
}
