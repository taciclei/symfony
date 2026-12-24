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
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\HostRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;

final class MatcherPatternLanguage extends ExpressionLanguage
{
    public function __construct(private Closure $callback)
    {
    }

    public function evaluate(Expression|string $expression, array $values = []): mixed
    {
        return ($this->callback)($expression, $values);
    }
}

final class RequestMatcherPatternBoundaryTest extends TestCase
{
    public static function providePatterns(): iterable
    {
        yield 'host case' => [true, '^EXAMPLE\.test$', 'example.TEST', true];
        yield 'host dot' => [true, '^a.b$', "a\nb", false];
        yield 'host dollar' => [true, '^host$', "host\n", true];
        yield 'host encoded' => [true, '%61', '%61', true];
        yield 'path case' => [false, '^/foo$', '/Foo', false];
        yield 'path dot' => [false, '^/a.b$', '/a%0Ab', true];
        yield 'path dollar' => [false, '^/a$', '/a%0A', false];
        yield 'path plus' => [false, '^/a\+\+ b$', '/a+%2B%20b', true];
        yield 'path nested escape' => [false, '^/%61$', '/%2561', true];
        yield 'path invalid escape' => [false, '^/%G0$', '/%G0', true];
        yield 'path NUL' => [false, "^/\0$", '/%00', true];
        yield 'path raw byte' => [false, "^/\xFF$", '/%ff', true];
        yield 'path quantifier' => [false, '^/a{2,3}$', '/aa', true];
        yield 'empty pattern' => [false, '', '/', true];
    }

    #[DataProvider('providePatterns')]
    public function testPatternFraming(bool $host, string $pattern, string $subject, bool $expected)
    {
        $request = new class($subject) extends Request {
            public function __construct(private string $subject)
            {
            }

            public function getPathInfo(): string
            {
                return $this->subject;
            }

            public function getHost(): string
            {
                return $this->subject;
            }
        };
        $framed = '{'.$pattern.($host ? '}i' : '}sD');
        self::assertSame($framed, extension_loaded('symfony_rust') ? symfony_rust_matcher_pattern($pattern, $host) : $framed);
        $matcher = $host ? new HostRequestMatcher($pattern) : new PathRequestMatcher($pattern);
        self::assertSame($expected, $matcher->matches($request));
    }

    public static function provideAttributes(): iterable
    {
        yield 'empty' => [[], [], true];
        yield 'missing' => [['foo' => ''], [], false];
        yield 'integer' => [['foo' => '1'], ['foo' => 1], false];
        yield 'boolean' => [['foo' => '1'], ['foo' => true], false];
        yield 'callable' => [['foo' => ''], ['foo' => static fn () => 1], false];
        yield 'object' => [['foo' => ''], ['foo' => new stdClass()], false];
        yield 'array' => [['foo' => ''], ['foo' => []], false];
        yield 'numeric key' => [[-42 => '^0$'], [-42 => '0'], true];
        yield 'raw key and value' => [["\0\xFF" => "^\xFF\0$"], ["\0\xFF" => "\xFF\0"], true];
        yield 'dot' => [['foo' => '^a.b$'], ['foo' => "a\nb"], true];
        yield 'dollar' => [['foo' => '^a$'], ['foo' => "a\n"], false];
        yield 'case' => [['foo' => '^A$'], ['foo' => 'a'], false];
        yield 'coerce pattern' => [['foo' => 123], ['foo' => '123'], true];
        yield 'all' => [['a' => '', 'b' => '^b$'], ['a' => '', 'b' => 'b'], true];
        yield 'later miss' => [['a' => '', 'b' => '^b$'], ['a' => '', 'b' => 'c'], false];
    }

    #[DataProvider('provideAttributes')]
    public function testAttributeRules(array $patterns, array $attributes, bool $expected)
    {
        self::assertSame($expected, (new AttributesRequestMatcher($patterns))->matches(new Request(attributes: $attributes)));
    }

    public function testCurrentRuleIsCopiedBeforeTheLookupAndLaterReferencesStayLive()
    {
        $first = '^one$';
        $next = '^old$';
        $matcher = new AttributesRequestMatcher(['first' => &$first, 'next' => &$next]);
        $request = new Request();
        $request->attributes = new class($matcher, $first, $next) extends ParameterBag {
            public array $reads = [];

            public function __construct(private AttributesRequestMatcher $matcher, private string &$first, private string &$next)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = [$key, in_array('symfony_rust_matcher_attributes', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $this->first = 'changed';
                $this->next = '^two$';
                $this->matcher->__construct(['other' => 'never']);

                return 'first' === $key ? 'one' : 'two';
            }
        };
        self::assertTrue($matcher->matches($request));
        $native = extension_loaded('symfony_rust');
        self::assertSame([['first', $native], ['next', $native]], $request->attributes->reads);
        self::assertFalse($matcher->matches($request));
    }

    public function testNonStringSkipsConversionAndReleasesAttribute()
    {
        $pattern = new class implements Stringable {
            public function __toString(): string
            {
                throw new LogicException('Unexpected conversion.');
            }
        };
        $request = new Request();
        $request->attributes = new class extends ParameterBag {
            public WeakReference $weak;

            public function get(string $key, mixed $default = null): mixed
            {
                if ('first' !== $key) {
                    throw new LogicException('Unexpected lookup.');
                }
                $value = new stdClass();
                $this->weak = WeakReference::create($value);

                return $value;
            }
        };
        self::assertFalse((new AttributesRequestMatcher(['first' => $pattern, 'next' => '']))->matches($request));
        self::assertNull($request->attributes->weak->get());
    }

    public function testExpressionInputsAreSnapshotsInEvaluationOrder()
    {
        $request = new class extends Request {
            public string $verb = 'PATCH';
            public array $seen = [];

            public function &getMethod(): string
            {
                $this->seen[] = in_array('symfony_rust_matcher_context', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

                return $this->verb;
            }

            public function getPathInfo(): string
            {
                $this->verb = 'PUT';

                return '/%ff%00+%2B%20%2561';
            }

            public function getHost(): string
            {
                return 'host';
            }

            public function getClientIp(): ?string
            {
                $this->attributes = new ParameterBag(['final' => $this]);

                return null;
            }
        };
        $expression = new Expression('value');
        $language = new MatcherPatternLanguage(static function ($actual, $values) use ($expression, $request) {
            self::assertSame($expression, $actual);
            self::assertSame(['request' => $request, 'method' => 'PATCH', 'path' => "/\xFF\0++ %61", 'host' => 'host', 'ip' => null, 'attributes' => ['final' => $request]], $values);

            return '0';
        });
        self::assertFalse((new ExpressionRequestMatcher($language, $expression))->matches($request));
        self::assertSame([extension_loaded('symfony_rust')], $request->seen);
    }

    public function testExpressionReceiverAndArgumentAreSelectedBeforeTheGetters()
    {
        $old = new MatcherPatternLanguage(static fn ($expression) => 'original' === $expression);
        $matcher = new ExpressionRequestMatcher($old, 'original');
        $request = new class($matcher) extends Request {
            public function __construct(private ExpressionRequestMatcher $matcher)
            {
                parent::__construct();
            }

            public function getMethod(): string
            {
                $this->matcher->__construct(new MatcherPatternLanguage(static fn () => false), 'new');

                return 'GET';
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertFalse($matcher->matches($request));
    }

    public function testCachedExpressionCallbacksReleaseEachRequest()
    {
        $matcher = new ExpressionRequestMatcher(new MatcherPatternLanguage(static fn ($expression, $values) => $values['path'] === $values['attributes']['path']), 'same');
        foreach (['/first', '/second'] as $path) {
            $request = Request::create($path);
            $request->attributes->set('path', $path);
            $weak = WeakReference::create($request);
            self::assertTrue($matcher->matches($request));
            unset($request);
            self::assertNull($weak->get());
        }
    }

    public function testExceptionReleasesContextTemporaries()
    {
        $request = new class extends Request {
            public WeakReference $weak;

            public function getClientIp(): ?string
            {
                $this->attributes = new class($this) extends ParameterBag {
                    public function __construct(private Request $request)
                    {
                    }

                    public function all(?string $key = null): array
                    {
                        $item = new stdClass();
                        $this->request->weak = WeakReference::create($item);

                        return [$item];
                    }
                };

                return null;
            }
        };
        $failure = new LogicException('Evaluation failed.');
        $matcher = new ExpressionRequestMatcher(new MatcherPatternLanguage(static fn () => throw $failure), 'error');
        try {
            $matcher->matches($request);
            self::fail('Expected evaluation to throw.');
        } catch (LogicException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertNull($request->weak->get());
    }
}
