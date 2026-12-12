<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\AcceptHeaderItem;

final class AcceptHeaderItemBoundaryTest extends TestCase
{
    public function testConstructorKeepsLiveValuesAndVirtualSetterOrder()
    {
        $later = 'old';
        $calls = [];
        $first = new class($later, $calls) implements Stringable {
            public function __construct(public string &$later, public array &$calls)
            {
            }

            public function __toString(): string
            {
                $this->later = 'new';
                $this->calls[] = ['convert', in_array('symfony_rust_accept_item_init', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return 'one';
            }
        };
        $item = new class('text/plain', ['first' => $first, 'later' => &$later, 'flag' => true, 0 => 12], $calls) extends AcceptHeaderItem {
            public function __construct(string $value, array $attributes, public array &$calls)
            {
                parent::__construct($value, $attributes);
            }

            public function setAttribute(string $name, string $value): static
            {
                $this->calls[] = [$name, $value];

                return parent::setAttribute($name, $value);
            }
        };
        self::assertSame([['convert', extension_loaded('symfony_rust')], ['first', 'one'], ['later', 'new'], ['flag', '1'], ['0', '12']], $calls);
        self::assertSame(['first' => 'one', 'later' => 'new', 'flag' => '1', 0 => '12'], $item->getAttributes());
    }

    public function testConstructorKeepsEarlierWritesWhenTypedConversionFails()
    {
        $item = (new ReflectionClass(AcceptHeaderItem::class))->newInstanceWithoutConstructor();
        try {
            $item->__construct('new', ['q' => '0.25', 'ok' => 'yes', 'bad' => []]);
            self::fail('The value must fail string conversion.');
        } catch (TypeError $error) {
            self::assertStringContainsString('AcceptHeaderItem::setAttribute(): Argument #2 ($value) must be of type string, array given', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_accept_item_init', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame('new', $item->getValue());
        self::assertSame(0.25, $item->getQuality());
        self::assertSame(['ok' => 'yes'], $item->getAttributes());
    }

    public function testDiscardedSetterReturnIsDestroyedBeforeTheNextAttribute()
    {
        $calls = [];
        $item = new class('value', [], $calls) extends AcceptHeaderItem {
            public bool $temporary = false;

            public function __construct(string $value, array $attributes, public array &$calls)
            {
                parent::__construct($value, $attributes);
            }

            public function setAttribute(string $name, string $value): static
            {
                $this->calls[] = $name;
                parent::setAttribute($name, $value);
                $clone = clone $this;
                $clone->temporary = true;

                return $clone;
            }

            public function __destruct()
            {
                if ($this->temporary) {
                    $this->calls[] = 'release';
                    throw new RuntimeException('Setter return failed.');
                }
            }
        };
        try {
            $item->__construct('new', ['first' => 'one', 'second' => 'two'], $calls);
            self::fail('The temporary must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Setter return failed.', $error->getMessage());
        }
        self::assertSame(['first', 'release'], $calls);
        self::assertSame(['first' => 'one'], $item->getAttributes());
    }

    #[DataProvider('provideQualityStrings')]
    public function testQualityAttributeKeepsPhpFloatCastingAndExactName(string $value, float $expected)
    {
        $item = new AcceptHeaderItem('value', ['Q' => 'upper', "q\0" => 'binary', 'q' => $value]);
        self::assertSame($expected, $item->getQuality());
        self::assertSame(['Q' => 'upper', "q\0" => 'binary'], $item->getAttributes());
        self::assertSame($item, $item->setAttribute('q', $value));
    }

    public static function provideQualityStrings(): array
    {
        return [['0.75suffix', 0.75], ['  -2e1 ', -20.0], ['bad', 0.0], ['NAN', 0.0], ['1e999', \INF], ['-1e999', -\INF], ['', 0.0], ['0x10', 0.0]];
    }

    #[DataProvider('provideRenderedQualities')]
    public function testRenderKeepsQualityThresholdAndFloatCodec(float $quality, string $expected)
    {
        $precision = ini_set('precision', '3');
        try {
            $item = (new AcceptHeaderItem("v\0\xff"))->setQuality($quality);
            self::assertSame("v\0\xff".$expected, (string) $item);
        } finally {
            ini_set('precision', $precision);
        }
    }

    public static function provideRenderedQualities(): array
    {
        return [[-\INF, ';q=-IN'], [-2.0, ';q=-2'], [-0.0, ';q=-0'], [0.0, ';q=0'], [0.123456, ';q=0.123'], [0.999999, ';q=1'], [1.0, ''], [2.0, ''], [\INF, ''], [\NAN, '']];
    }

    public function testRenderingSnapshotsPrefixBeforeAttributeConversionAndKeepsPrivateScope()
    {
        $item = new class('old') extends AcceptHeaderItem {
            public function getValue(): string
            {
                throw new LogicException('Getter must not run.');
            }

            public function getQuality(): float
            {
                throw new LogicException('Getter must not run.');
            }

            public function getAttributes(): array
            {
                throw new LogicException('Getter must not run.');
            }
        };
        $item->setQuality(0.5);
        $frames = [];
        $value = new class($item, $frames) implements Stringable {
            public function __construct(public AcceptHeaderItem $item, public array &$frames)
            {
            }

            public function __toString(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->item->setValue('new')->setQuality(0.1);

                return 'a b';
            }
        };
        (new ReflectionProperty(AcceptHeaderItem::class, 'attributes'))->setValue($item, ['name' => $value]);
        self::assertSame('old;q=0.5; name="a b"', (string) $item);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_accept_item_render', $frames, true));
    }

    public function testFactoryKeepsEmptyInputDuplicatesFlagsAndSelfConstruction()
    {
        $class = new class('unused') extends AcceptHeaderItem {};
        $item = $class::fromString('"x;y"; Q=0.2;q=0.7; FLAG;name=first;name="last value"');
        self::assertSame(AcceptHeaderItem::class, $item::class);
        self::assertSame('x;y', $item->getValue());
        self::assertSame(0.7, $item->getQuality());
        self::assertSame(['flag' => '1', 'name' => 'last value'], $item->getAttributes());
        self::assertSame('', AcceptHeaderItem::fromString(null)->getValue());
        self::assertSame('', AcceptHeaderItem::fromString(';;;')->getValue());
    }
}
