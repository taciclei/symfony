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
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\AcceptHeaderItem;

final class AcceptHeaderBoundaryTest extends TestCase
{
    public function testConstructionUsesVirtualAddAndKeepsPartialState()
    {
        $header = new class([]) extends AcceptHeader {
            public array $calls = [];

            public function add(AcceptHeaderItem $item): static
            {
                $this->calls[] = [$item->getValue(), in_array('symfony_rust_accept_header_init', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return parent::add($item);
            }
        };
        $first = new AcceptHeaderItem('first');
        try {
            $header->__construct([$first, new stdClass()]);
            self::fail('The second item must fail.');
        } catch (TypeError $error) {
            self::assertStringContainsString('must be of type Symfony\\Component\\HttpFoundation\\AcceptHeaderItem, stdClass given', $error->getMessage());
        }
        self::assertSame([['first', extension_loaded('symfony_rust')]], $header->calls);
        self::assertSame(['first' => $first], $header->all());
    }

    public function testSortingKeepsComparisonOrderAndCachedState()
    {
        $calls = [];
        $make = static function ($name, $index) use (&$calls) {
            return new class($name, $index, $calls) extends AcceptHeaderItem {
                public function __construct(public string $name, int $index, public array &$calls)
                {
                    parent::__construct($name);
                    $this->setQuality(0.5)->setIndex($index);
                }

                public function getQuality(): float
                {
                    $this->calls[] = [$this->name.'.quality', in_array('symfony_rust_accept_header_compare', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                    return parent::getQuality();
                }

                public function getIndex(): int
                {
                    $this->calls[] = [$this->name.'.index', in_array('symfony_rust_accept_header_compare', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                    return parent::getIndex();
                }
            };
        };
        $a = $make('A', 0);
        $b = $make('B', 1);
        $header = new AcceptHeader([$a, $b]);
        self::assertSame('A;q=0.5,B;q=0.5', (string) $header);
        self::assertSame([], $calls);
        self::assertSame(['A' => $a, 'B' => $b], $header->all());
        self::assertSame(array_map(static fn ($call) => [$call, extension_loaded('symfony_rust')], ['B.quality', 'A.quality', 'A.index', 'B.index']), $calls);
        $calls = [];
        $b->setQuality(1);
        self::assertSame($a, $header->first());
        self::assertSame([], $calls);
        $header->add($b);
        self::assertSame($b, $header->first());
        self::assertSame(array_map(static fn ($call) => [$call, extension_loaded('symfony_rust')], ['B.quality', 'A.quality']), $calls);
    }

    public function testFailedComparisonKeepsDirtyStateAndCanBeRetried()
    {
        $bad = new class('second') extends AcceptHeaderItem {
            public bool $fail = true;

            public function getQuality(): float
            {
                if ($this->fail) {
                    throw new RuntimeException('Comparison failed.');
                }

                return 1.0;
            }
        };
        $first = (new AcceptHeaderItem('first'))->setQuality(0.5);
        $header = new AcceptHeader([$first, $bad]);
        try {
            $header->all();
            self::fail('Comparison must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Comparison failed.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_accept_header_sort', array_column($error->getTrace(), 'function'), true));
        }
        self::assertFalse((new ReflectionProperty(AcceptHeader::class, 'sorted'))->getValue($header));
        $bad->fail = false;
        self::assertSame($bad, $header->first());
    }

    public function testReplacingItemPublishesBeforeDestructorAndDirtyFlag()
    {
        $header = new AcceptHeader([]);
        $calls = [];
        $old = new class('same', $header, $calls) extends AcceptHeaderItem {
            public function __construct(string $value, public AcceptHeader $header, public array &$calls)
            {
                parent::__construct($value);
            }

            public function __destruct()
            {
                $this->calls[] = (new ReflectionProperty(AcceptHeader::class, 'sorted'))->getValue($this->header);
                throw new RuntimeException('Item release failed.');
            }
        };
        $header->add($old);
        $header->all();
        unset($old);
        $replacement = new AcceptHeaderItem('same');
        try {
            $header->add($replacement);
            self::fail('Replacement must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Item release failed.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_accept_header_add', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame([true], $calls);
        self::assertTrue((new ReflectionProperty(AcceptHeader::class, 'sorted'))->getValue($header));
        self::assertSame($replacement, $header->get('same'));
    }

    public function testExactLookupAvoidsFallbackAndPreservesIdentity()
    {
        $item = new class('Text/Plain', ['B' => 'two', 'a' => 'one']) extends AcceptHeaderItem {
            public bool $fail = false;

            public function getValue(): string
            {
                if ($this->fail) {
                    throw new LogicException('Fallback must not run.');
                }

                return parent::getValue();
            }

            public function getQuality(): float
            {
                throw new LogicException('Quality must not be read.');
            }
        };
        $header = new AcceptHeader([$item]);
        $item->fail = true;
        self::assertSame($item, $header->get('Text/Plain;a=one;B=two;q=0'));
        self::assertTrue($header->has('Text/Plain;B=two;a=one'));
    }

    public function testFilterKeepsSnapshotAndLiveReferenceEntries()
    {
        $header = new AcceptHeader([]);
        $replacement = new AcceptHeaderItem('replacement');
        $later = new AcceptHeaderItem('old');
        $first = new class('first', $header, $later, $replacement) extends AcceptHeaderItem {
            public function __construct(string $name, public AcceptHeader $header, public AcceptHeaderItem &$later, public AcceptHeaderItem $replacement)
            {
                parent::__construct($name);
            }

            public function getValue(): string
            {
                $this->later = $this->replacement;
                (new ReflectionProperty(AcceptHeader::class, 'items'))->setValue($this->header, []);

                return parent::getValue();
            }
        };
        (new ReflectionProperty(AcceptHeader::class, 'items'))->setValue($header, ['first' => $first, 'later' => &$later]);
        self::assertSame(['first' => $first, 'replacement' => $replacement], $header->filter('/.*/')->all());
        self::assertSame([], $header->all());
    }

    public function testFilterRetainsSelectedReferencesUntilConstruction()
    {
        $selected = new AcceptHeaderItem('old');
        $replacement = new AcceptHeaderItem('new');
        $second = new class('second', $selected, $replacement) extends AcceptHeaderItem {
            public function __construct(string $name, public AcceptHeaderItem &$slot, public AcceptHeaderItem $replacement)
            {
                parent::__construct($name);
            }

            public function getValue(): string
            {
                $this->slot = $this->replacement;

                return parent::getValue();
            }
        };
        $header = new AcceptHeader([]);
        (new ReflectionProperty(AcceptHeader::class, 'items'))->setValue($header, ['first' => &$selected, 'second' => $second]);
        self::assertSame(['new' => $replacement, 'second' => $second], $header->filter('/.*/')->all());
    }

    public function testFactoryAndFilterKeepSelfScopeDuplicateOrderAndIndices()
    {
        $class = new class([]) extends AcceptHeader {};
        $header = $class::fromString('a;q=0.5,b;q=0.5,a;q=0.5');
        self::assertSame(AcceptHeader::class, $header::class);
        self::assertSame('a;q=0.5,b;q=0.5', (string) $header);
        self::assertSame(['b', 'a'], array_keys($header->all()));
        self::assertSame(2, $header->get('a')->getIndex());
        self::assertSame(AcceptHeader::class, $class->filter('/.*/')::class);
    }
}
