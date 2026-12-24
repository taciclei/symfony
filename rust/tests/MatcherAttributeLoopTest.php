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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;

final class MatcherAttributeLoopTest extends TestCase
{
    private function warm(array $rules, array $values): AttributesRequestMatcher
    {
        $matcher = new AttributesRequestMatcher($rules);
        $request = new Request(attributes: $values);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));

        return $matcher;
    }

    public static function provideKeys(): iterable
    {
        yield 'named' => ['a', 'b'];
        yield 'null byte' => ["a\0b", "a\0c"];
        yield 'invalid UTF-8' => ["\xff", "\xff\xff"];
        yield 'numeric string' => ['01', '02'];
        yield 'mixed' => ['a', 27];
        yield 'packed' => [0, 1];
        yield 'sparse' => [-1, 1234];
    }

    #[DataProvider('provideKeys')]
    public function testTheLiveBagReceivesTheOriginalKeyOnce(string|int $first, string|int $second)
    {
        $matcher = $this->warm([$first => '^one$', $second => '^two$'], [$first => 'one', $second => 'two']);
        $request = new Request();
        $request->attributes = $bag = new class extends ParameterBag {
            public array $reads = [];
            public string $value = 'one';

            public function &get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = [$key, func_num_args()];
                if (2 === count($this->reads)) {
                    $this->value = 'two';
                }

                return $this->value;
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertSame([[(string) $first, 1], [(string) $second, 1]], $bag->reads);
        self::assertSame('two', $bag->value);
    }

    public static function provideFailures(): iterable
    {
        yield 'null' => [null];
        yield 'non-string' => [false];
        yield 'mismatch' => ['no'];
        yield 'object' => [new stdClass()];
    }

    #[DataProvider('provideFailures')]
    public function testStopsAtFirstFailureAndRecovers(mixed $value)
    {
        $matcher = $this->warm(['one' => '^a$', 'two' => '^b$'], ['one' => 'a', 'two' => 'b']);
        $request = new Request();
        $request->attributes = $bag = new class($value) extends ParameterBag {
            public array $reads = [];

            public function __construct(public mixed $first)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = $key;

                return 'one' === $key ? $this->first : 'b';
            }
        };
        self::assertFalse($matcher->matches($request));
        self::assertSame(['one'], $bag->reads);
        $bag->first = 'a';
        self::assertTrue($matcher->matches($request));
        self::assertSame(['one', 'one', 'two'], $bag->reads);
    }

    public function testPropertyGetterCanReplaceTheBagOnEveryRead()
    {
        $matcher = $this->warm(['a' => '^a$', 'b' => '^b$'], ['a' => 'a', 'b' => 'b']);
        $request = new class extends Request {
            public int $reads = 0;
            public ParameterBag $attributes {
                get {
                    return new ParameterBag(1 === ++$this->reads ? ['a' => 'a'] : ['b' => 'b']);
                }
            }

            public function __construct()
            {
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertSame(2, $request->reads);
        self::assertFalse($matcher->matches($request));
        self::assertSame(3, $request->reads);
    }

    public function testReplacementReleasesThePreviousBagBeforeTheNextGet()
    {
        $matcher = $this->warm(['a' => '^a$', 'b' => '^b$'], ['a' => 'a', 'b' => 'b']);
        $request = new Request();
        $request->attributes = new class($request) extends ParameterBag {
            public function __construct(private Request $request)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->request->attributes = new ParameterBag();

                return $key;
            }

            public function __destruct()
            {
                $this->request->attributes->set('b', 'b');
            }
        };
        $weak = WeakReference::create($request->attributes);
        self::assertTrue($matcher->matches($request));
        self::assertNull($weak->get());
        self::assertSame(['b' => 'b'], $request->attributes->all());
    }

    public function testExceptionAfterReentryReleasesTheBag()
    {
        $matcher = $this->warm(['a' => '^a$', 'b' => '^b$'], ['a' => 'a', 'b' => 'b']);
        $error = new RuntimeException('get');
        $request = new Request();
        $request->attributes = new class($request, $matcher, $error) extends ParameterBag {
            public function __construct(private Request $request, private AttributesRequestMatcher $matcher, private Throwable $error)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                if ('b' === $key) {
                    $this->request->attributes = new ParameterBag(['a' => 'a', 'b' => 'b']);
                    if ($this->matcher->matches($this->request)) {
                        throw $this->error;
                    }
                }

                return $key;
            }
        };
        $weak = WeakReference::create($request->attributes);
        try {
            $matcher->matches($request);
            self::fail('The exception must propagate.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertNull($weak->get());
        self::assertTrue($matcher->matches($request));
    }

    public function testTheOuterPlanAndTheBagHaveDifferentLifetimes()
    {
        $matcher = $this->warm(['a' => '^1$', 'b' => '^2$'], ['a' => '1', 'b' => '2']);
        $request = new Request();
        $request->attributes = $bag = new class($matcher) extends ParameterBag {
            public array $reads = [];

            public function __construct(private AttributesRequestMatcher $matcher)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = $key;
                if ('a' === $key) {
                    $this->matcher->__construct(['other' => '^three$']);
                    if (!$this->matcher->matches(new Request(attributes: ['other' => 'three']))) {
                        throw new LogicException('Nested match failed.');
                    }

                    return '1';
                }

                return '2';
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertSame(['a', 'b'], $bag->reads);
        self::assertFalse($matcher->matches($request));
        self::assertSame(['a', 'b', 'other'], $bag->reads);
    }

    public function testEachVirtualGetObservesThePreviousPcreResult()
    {
        $matcher = $this->warm(['a' => '^one$', 'b' => '^two$'], ['a' => 'one', 'b' => 'two']);
        $request = new Request();
        $request->attributes = $bag = new class extends ParameterBag {
            public array $errors = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->errors[] = preg_last_error();
                preg_match('//u', "\xff");

                return 'a' === $key ? 'one' : 'two';
            }
        };
        preg_match('//u', "\xff");
        $matched = $matcher->matches($request);
        $error = preg_last_error();
        self::assertTrue($matched);
        self::assertSame([\PREG_BAD_UTF8_ERROR, \PREG_NO_ERROR], $bag->errors);
        self::assertSame(\PREG_NO_ERROR, $error);
    }

    public function testInvalidPatternWarnsAfterReadingItsSubjectOnEachCall()
    {
        $matcher = $this->warm(['a' => 'a', 'b' => 'b'], ['a' => 'a', 'b' => 'b']);
        $matcher->__construct(['a' => 'a', 'b' => '(', 'c' => 'c']);
        $request = new Request();
        $request->attributes = $bag = new class extends ParameterBag {
            public array $events = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->events[] = $key;

                return $key;
            }
        };
        set_error_handler(static function (int $level, string $message) use ($bag): bool {
            $bag->events[] = [$level, str_starts_with($message, 'preg_match(): Compilation failed')];

            return true;
        });
        try {
            self::assertFalse($matcher->matches($request));
            self::assertFalse($matcher->matches($request));
        } finally {
            restore_error_handler();
        }
        self::assertSame(['a', 'b', [\E_WARNING, true], 'a', 'b', [\E_WARNING, true]], $bag->events);
    }

    public function testChangingAReferencedPatternDisablesThePreparedPlan()
    {
        $matcher = $this->warm(['a' => '^one$', 'b' => '^two$'], ['a' => 'one', 'b' => 'two']);
        $request = new Request();
        $request->attributes = $bag = new class extends ParameterBag {
            public string $second = '^two$';

            public function get(string $key, mixed $default = null): mixed
            {
                $this->second = '^changed$';

                return 'a' === $key ? 'one' : 'changed';
            }
        };
        $matcher->__construct(['a' => '^one$', 'b' => &$bag->second]);
        self::assertTrue($matcher->matches($request));
        self::assertSame('^changed$', $bag->second);
    }

    public function testTheNativePlanUsesOneBatchAndKeepsTheSingleReader()
    {
        $request = new Request(attributes: ['key' => 'v']);
        $calls = [];
        $read = static function (Request $current, string $key) use (&$calls) {
            $calls[] = ['get', $key];

            return $current->attributes->get($key);
        };
        $batch = static function (Request $current, array $patterns) use (&$calls) {
            $calls[] = ['batch', $patterns];

            return false;
        };
        $frames = ['key' => '{v}sD'];
        $state = [$request, $read, $frames, $batch];
        $native = extension_loaded('symfony_rust');
        self::assertTrue($native ? symfony_rust_matcher_attributes([&$state]) : 'v' === $read($request, 'key'));
        $frames['b'] = '{w}sD';
        $state[2] = $frames;
        self::assertFalse($native ? symfony_rust_matcher_attributes([&$state]) : $batch($request, $frames));
        self::assertSame([['get', 'key'], ['batch', $frames]], $calls);
    }
}
