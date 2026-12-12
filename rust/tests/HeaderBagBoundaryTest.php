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
use Symfony\Component\HttpFoundation\HeaderBag;

final class HeaderBagBoundaryTest extends TestCase
{
    public function testConstructorCallsSetWithoutCallingAnOverriddenAdd()
    {
        $bag = new class(['X_A' => 'first', 'x-a' => 'last']) extends HeaderBag {
            public array $frames = [];

            public function add(array $headers): void
            {
                throw new LogicException('The constructor must call set directly.');
            }

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                parent::set($key, $values, $replace);
            }
        };
        self::assertSame(['x-a' => ['last']], $bag->all());
        self::assertCount(2, $bag->frames);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_add', $bag->frames[0], true));
    }

    #[DataProvider('queries')]
    public function testQueriesKeepVirtualAll(string $method, array $arguments, mixed $expected)
    {
        $bag = new class extends HeaderBag {
            public array $frames;
            public array $arguments;

            public function all(?string $key = null): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->arguments = func_get_args();

                return null === $key ? ['x-test' => ['one'], 42 => ['numeric']] : ['one', null, 'two'];
            }
        };
        self::assertSame($expected, $bag->$method(...$arguments));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_'.$method, $bag->frames, true));
        self::assertSame(in_array($method, ['keys', 'has'], true) ? [] : ['X_Test'], $bag->arguments);
    }

    public static function queries(): iterable
    {
        yield ['keys', [], ['x-test', '42']];
        yield ['has', ['X_Test'], true];
        yield ['get', ['X_Test'], 'one'];
        yield ['contains', ['X_Test', 'two'], true];
    }

    public function testBinaryNormalizationAndAppendKeepReferences()
    {
        $shared = 'first';
        $bag = new HeaderBag(["X_\xff\0" => ['named' => &$shared]]);
        $clone = clone $bag;
        $bag->set("x-\xff\0", ['other' => 'second'], false);
        $shared = 'changed';
        self::assertSame(['changed', 'second'], $bag->all("X_\xff\0"));
        self::assertSame(['changed'], $clone->all("x-\xff\0"));
        $bag->set('Null', null);
        self::assertTrue($bag->has('NULL'));
        self::assertNull($bag->get('null', 'fallback'));
    }

    public function testCacheParsingRunsAfterHeaderPublicationAndKeepsFailureIdentity()
    {
        $exception = new RuntimeException('Header parsing failed.');
        $bag = new class($exception) extends HeaderBag {
            public array $seen;
            public array $frames;

            public function __construct(private RuntimeException $exception)
            {
            }

            protected function parseCacheControl(string $header): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->seen = $this->all('cache-control');
                throw $this->exception;
            }
        };
        try {
            $bag->set('Cache_Control', ['public', 'max-age=42']);
            self::fail('The parser must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
            self::assertSame(['public', 'max-age=42'], $bag->seen);
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_set', $bag->frames, true));
        }
    }

    public function testSetKeepsPropertyHookReadCounts()
    {
        $bag = new class extends HeaderBag {
            public int $reads = 0;
            protected array $headers = [] {
                &get {
                    ++$this->reads;

                    return $this->headers;
                }
            }
        };
        $bag->set('X_Test', ['first']);
        $bag->set('X_Test', ['second'], false);
        self::assertSame(4, $bag->reads);
        self::assertSame(['first', 'second'], $bag->all('x-test'));
    }

    public function testStringRenderingKeepsOrderPaddingAndNativeCallbacks()
    {
        $frames = [];
        $value = new class($frames) implements Stringable {
            public function __construct(private array &$frames)
            {
            }

            public function __toString(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'value';
            }
        };
        $bag = new HeaderBag(['z' => null, 'x_long' => [$value, 'second']]);
        self::assertSame("X-Long: value\r\nX-Long: second\r\nZ:      \r\n", (string) $bag);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_string', $frames, true));
        self::assertSame(['z', 'x-long'], $bag->keys());
    }

    public function testDateKeepsVirtualLookupAndCopiesItsDefault()
    {
        $bag = new class extends HeaderBag {
            public array $frames;

            public function get(string $key, ?string $default = null): ?string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return null;
            }
        };
        $default = new DateTimeImmutable('2020-01-02T03:04:05+02:00');
        $actual = $bag->getDate('missing', $default);
        self::assertEquals($default, $actual);
        self::assertNotSame($default, $actual);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_date', $bag->frames, true));
    }

    public function testDirectivesKeepProtectedFormattingAndPartialMutation()
    {
        $bag = new class extends HeaderBag {
            public array $frames;

            protected function getCacheControlHeader(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::getCacheControlHeader();
            }
        };
        $bag->addCacheControlDirective('z', 'a b');
        self::assertSame('z="a b"', $bag->get('cache-control'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_header_cache_change', $bag->frames, true));
        $bag->removeCacheControlDirective('z');
        self::assertFalse($bag->hasCacheControlDirective('z'));
    }

    public function testReplacePreservesDestructorReentryBeforeAdd()
    {
        $bag = new HeaderBag();
        $value = new class($bag) {
            public function __construct(private HeaderBag $bag)
            {
            }

            public function __destruct()
            {
                $this->bag->set('reentrant', 'kept');
            }
        };
        $bag->set('old', [$value]);
        unset($value);
        $bag->replace(['new' => 'value']);
        self::assertSame(['reentrant' => ['kept'], 'new' => ['value']], $bag->all());
    }

    public function testVirtualLookupStopsOnTheOriginalException()
    {
        $exception = new LogicException('Lookup failed.');
        $bag = new class($exception) extends HeaderBag {
            public function __construct(private LogicException $exception)
            {
            }

            public function all(?string $key = null): array
            {
                throw $this->exception;
            }
        };
        try {
            $bag->get('anything');
            self::fail('Lookup must throw.');
        } catch (LogicException $caught) {
            self::assertSame($exception, $caught);
        }
    }
}
