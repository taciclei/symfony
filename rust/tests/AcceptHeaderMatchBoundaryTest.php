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
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\AcceptHeaderItem;

final class AcceptHeaderMatchBoundaryTest extends TestCase
{
    #[DataProvider('provideRanges')]
    public function testMatchingKeepsByteRulesAndWildcardGuards(string $range, string $query, bool $expected)
    {
        self::assertSame($expected, (new ReflectionMethod(AcceptHeader::class, 'matches'))->invoke(new AcceptHeader([]), new AcceptHeaderItem($range), new AcceptHeaderItem($query)));
    }

    public static function provideRanges(): array
    {
        return [['*', '*', true], ['*/*', 'gzip', true], ['text/plain', '*', false], ['text', 'text/plain', false], ['TEXT/PLAIN', 'text/plain', true], ['*/plain', 'image/plain', true], ['text/*', 'text/plain/extra', true], ['text/plain', 'text/plain/extra', false], ['text/', 'text/', true], ['text/', 'text/plain', false], ['UTF-8', 'utf-8', true], ["x\0\xff", "X\0\xff", true], ["\xc0", "\xe0", false]];
    }

    #[DataProvider('provideScores')]
    public function testSpecificityKeepsMediaAndNonMediaRules(string $range, string $query, int $expected)
    {
        $item = new AcceptHeaderItem($range, ['q' => '0.3', 'a' => '1', 'b' => '2']);
        self::assertSame($expected + 2, (new ReflectionMethod(AcceptHeader::class, 'getSpecificity'))->invoke(new AcceptHeader([]), $item, new AcceptHeaderItem($query)));
    }

    public static function provideScores(): array
    {
        return [['*', 'gzip', 1000], ['gzip', 'gzip', 2000], ['*/*', 'text/plain', 1000], ['text/*', 'text/plain', 2000], ['*/plain', 'text/plain', 3000], ['text/', 'gzip', 3000], ['gzip', 'text/plain', 2000]];
    }

    public function testNullFlagReturnsImmediatelyBeforeLaterParameters()
    {
        $range = new class('text/plain') extends AcceptHeaderItem {
            public function getAttributes(): array
            {
                return ['flag' => null, 'later' => 'mismatch'];
            }
        };
        $query = new class('text/plain') extends AcceptHeaderItem {
            public function getAttributes(): array
            {
                return ['flag' => null, 'later' => 'other'];
            }
        };
        self::assertTrue((new ReflectionMethod(AcceptHeader::class, 'rangeParametersMatch'))->invoke(new AcceptHeader([]), $range, $query));
        self::assertFalse((new ReflectionMethod(AcceptHeader::class, 'rangeParametersMatch'))->invoke(new AcceptHeader([]), new AcceptHeaderItem('text/plain', ['flag' => 'value']), $query));
        $missing = new AcceptHeaderItem('text/plain', ['later' => 'mismatch']);
        self::assertFalse((new ReflectionMethod(AcceptHeader::class, 'rangeParametersMatch'))->invoke(new AcceptHeader([]), $range, $missing));
    }

    public function testParameterConversionReadsQueryBeforeRange()
    {
        $calls = [];
        $make = static function ($name) use (&$calls) {
            return new class($name, $calls) implements Stringable {
                public function __construct(public string $name, public array &$calls)
                {
                }

                public function __toString(): string
                {
                    $this->calls[] = [$this->name, in_array('symfony_rust_accept_header_parameters', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                    return 'VaLuE';
                }
            };
        };
        $range = new AcceptHeaderItem('x');
        $query = new AcceptHeaderItem('x');
        $property = new ReflectionProperty(AcceptHeaderItem::class, 'attributes');
        $property->setValue($range, ['A' => $make('range')]);
        $property->setValue($query, ['a' => $make('query')]);
        self::assertTrue((new ReflectionMethod(AcceptHeader::class, 'rangeParametersMatch'))->invoke(new AcceptHeader([]), $range, $query));
        self::assertSame([['query', extension_loaded('symfony_rust')], ['range', extension_loaded('symfony_rust')]], $calls);
    }

    public function testCanonicalKeyKeepsNullFlagsBinaryNamesAndSortedAttributes()
    {
        $item = new class('Value') extends AcceptHeaderItem {
            public function getAttributes(): array
            {
                return ['Z' => 'a b', 'a' => true, 0 => null, 'Q' => '0.2', "B\0" => 'x;y'];
            }
        };
        self::assertSame("Value;0;a=1;b\0=\"x;y\";z=\"a b\"", (new ReflectionMethod(AcceptHeader::class, 'getCanonicalKey'))->invoke(new AcceptHeader([]), $item));
    }

    public function testCanonicalConversionsKeepReferencesAndReadValueLast()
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
                $this->calls[] = ['convert', in_array('symfony_rust_accept_header_canonical', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return 'raw space';
            }
        };
        $item = new class('Value', $first, $later, $calls) extends AcceptHeaderItem {
            public function __construct(string $value, public Stringable $first, public string &$later, public array &$calls)
            {
                parent::__construct($value);
            }

            public function getAttributes(): array
            {
                $this->calls[] = ['attributes'];

                return ['z' => &$this->later, 'a' => $this->first];
            }

            public function getValue(): string
            {
                $this->calls[] = ['value'];

                return parent::getValue();
            }
        };
        self::assertSame('Value;a=raw space;z=new', (new ReflectionMethod(AcceptHeader::class, 'getCanonicalKey'))->invoke(new AcceptHeader([]), $item));
        self::assertSame([['attributes'], ['convert', extension_loaded('symfony_rust')], ['value']], $calls);
    }

    public function testMediaParamsRetainReferencesAndLastCaseCollision()
    {
        $value = 'old';
        $item = new class('x', $value) extends AcceptHeaderItem {
            public function __construct(string $name, public string &$slot)
            {
                parent::__construct($name);
            }

            public function getAttributes(): array
            {
                return ['A' => 'first', 'a' => &$this->slot, 'Q' => 'ignored', 0 => 'zero', "X\xff" => 'binary'];
            }
        };
        $params = (new ReflectionMethod(AcceptHeader::class, 'getMediaParams'))->invoke(new AcceptHeader([]), $item);
        $value = 'new';
        self::assertSame(['a' => 'new', 0 => 'zero', "x\xff" => 'binary'], $params);
    }

    public function testRemovingQualityReleasesOtherFreshAttributesAfterDestructorFailure()
    {
        $weak = null;
        $frames = [];
        $item = new class('x', $weak, $frames) extends AcceptHeaderItem {
            public function __construct(string $name, public ?WeakReference &$weak, public array &$frames)
            {
                parent::__construct($name);
            }

            public function getAttributes(): array
            {
                $keep = new stdClass();
                $this->weak = WeakReference::create($keep);

                return ['keep' => $keep, 'Q' => new class($this->frames) {
                    public function __construct(public array &$frames)
                    {
                    }

                    public function __destruct()
                    {
                        $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                        throw new RuntimeException('Quality release failed.');
                    }
                }];
            }
        };
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                (new ReflectionMethod(AcceptHeader::class, 'getMediaParams'))->invoke(new AcceptHeader([]), $item);
                self::fail('Quality destruction must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Quality release failed.', $error->getMessage());
                self::assertNull($weak->get());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_accept_header_params', $frames, true));
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public function testCanonicalCleanupReleasesFreshValuesOnLaterConversionFailure()
    {
        $weak = null;
        $item = new class('x', $weak) extends AcceptHeaderItem {
            public function __construct(string $name, public ?WeakReference &$weak)
            {
                parent::__construct($name);
            }

            public function getAttributes(): array
            {
                $first = new class implements Stringable {
                    public function __toString(): string
                    {
                        return 'first';
                    }
                };
                $this->weak = WeakReference::create($first);

                return ['a' => $first, 'b' => new stdClass()];
            }
        };
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                (new ReflectionMethod(AcceptHeader::class, 'getCanonicalKey'))->invoke(new AcceptHeader([]), $item);
                self::fail('String conversion must fail.');
            } catch (Error $error) {
                self::assertSame('Object of class stdClass could not be converted to string', $error->getMessage());
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }
}
