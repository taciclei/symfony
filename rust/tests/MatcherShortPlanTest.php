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

final class MatcherShortPlanTest extends TestCase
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
        yield 'leading zero' => ['01', 1];
        yield 'negative zero' => ['-0', 0];
        yield 'binary' => ["\xFF\0", "\xFE\0"];
        yield 'integer' => [0, 1];
        yield 'sparse' => [-10, 52];
        yield 'limits' => [\PHP_INT_MIN, \PHP_INT_MAX];
    }

    #[DataProvider('provideKeys')]
    public function testThePreparedMapReadsTheLatestValues(int|string $first, int|string $second)
    {
        $rules = [$first => '^a$', $second => '^b$'];
        $matcher = $this->warm($rules, [$first => 'a', $second => 'b']);
        $value = 'b';
        $request = new Request(attributes: [$first => 'a', $second => &$value]);
        self::assertTrue($matcher->matches($request));
        $value = null;
        self::assertFalse($matcher->matches($request));
        $value = 'b';
        self::assertTrue($matcher->matches($request));
        $request->attributes->remove((string) $first);
        self::assertFalse($matcher->matches($request));

        $matcher->__construct([$second => '^b$']);
        self::assertTrue($matcher->matches($request));
        $matcher->__construct($rules);
        self::assertFalse($matcher->matches($request));
    }

    public function testAnEqualRuleArrayMayContainLiveReferences()
    {
        $rules = ['a' => '^first$', 'b' => '^second$'];
        $matcher = $this->warm($rules, ['a' => 'first', 'b' => 'second']);
        $request = new Request();
        $request->attributes = $bag = new class extends ParameterBag {
            public string $rule = '^second$';

            public function get(string $key, mixed $default = null): mixed
            {
                if ('a' === $key) {
                    $this->rule = '^new$';

                    return 'first';
                }

                return 'new';
            }
        };
        $rules['b'] = &$bag->rule;
        $matcher->__construct($rules);
        self::assertTrue($matcher->matches($request));
        self::assertSame('^new$', $bag->rule);
    }

    public function testALazyBagCanReplaceItselfDuringTheFirstRead()
    {
        $matcher = $this->warm(['a' => 'one', 'b' => 'two'], ['a' => 'one', 'b' => 'two']);
        $request = new Request();
        $calls = 0;
        $request->attributes = (new ReflectionClass(ParameterBag::class))->newLazyGhost(static function (ParameterBag $bag) use ($request, &$calls) {
            ++$calls;
            $bag->__construct(['a' => 'one', 'b' => 'wrong']);
            $request->attributes = new ParameterBag(['b' => 'two']);
        });
        self::assertTrue($matcher->matches($request));
        self::assertSame(1, $calls);
        self::assertFalse($matcher->matches($request));
    }

    public function testTheRequestMayBeALazyProxy()
    {
        $matcher = $this->warm(['a' => 'one', 'b' => 'two'], ['a' => 'one', 'b' => 'two']);
        $target = new Request(attributes: ['a' => 'one', 'b' => 'two']);
        $request = (new ReflectionClass(Request::class))->newLazyProxy(static fn () => $target);
        self::assertTrue($matcher->matches($request));
        $target->attributes->remove('b');
        self::assertFalse($matcher->matches($request));
    }

    public function testAPreparedMapDoesNotRetainTheBagAcrossAPcreWarning()
    {
        $request = new Request(attributes: ['first' => 'one', 'second' => 'two']);
        $matcher = $this->warm(['first' => 'one', 'second' => 'two'], $request->attributes->all());
        $matcher->__construct(['first' => 'one', 'second' => '(']);
        $events = [];
        set_error_handler(static function (int $level, string $message) use ($request, &$events): bool {
            $weak = WeakReference::create($request->attributes);
            $request->attributes = new ParameterBag(['first' => 'one', 'second' => 'new']);
            $events[] = [$level, null === $weak->get()];

            return true;
        });
        try {
            self::assertFalse($matcher->matches($request));
            self::assertFalse($matcher->matches($request));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, true], [\E_WARNING, true]], $events);
    }

    public function testThePreparedBranchDistinguishesAMissFromARejectedMatch()
    {
        $rules = ['a' => 'one', 'b' => 'two'];
        $changed = $rules;
        $changed['b'] = 'updated';
        $request = new Request(attributes: ['a' => 'one', 'b' => 'two']);
        $frames = ['a' => '{one}sD', 'b' => '{two}sD'];
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_matcher_cached'));
        $matcher = $this->warm($rules, $request->attributes->all());
        self::assertTrue($native ? symfony_rust_matcher_cached($rules, $rules, $frames, $request) : $matcher->matches($request));
        $request->attributes->remove('b');
        self::assertFalse($native ? symfony_rust_matcher_cached($rules, $rules, $frames, $request) : $matcher->matches($request));
        self::assertNull($native ? symfony_rust_matcher_cached($changed, $rules, $frames, $request) : null);
        $request->attributes = new class extends ParameterBag {
        };
        self::assertSame($frames, $native ? symfony_rust_matcher_cached($rules, $rules, $frames, $request) : $frames);
    }

    public static function providePaths(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'slashes' => ['a%2fb', 'a/b'];
        yield 'zero' => ['0', '0'];
        yield 'binary' => ['/%FF%00%2B', "/\xff\0+"];
        yield 'incomplete escape' => ['/%0', '/%0'];
        yield 'long' => [str_repeat('%41', 8192), str_repeat('A', 8192)];
    }

    #[DataProvider('providePaths')]
    public function testTheContextHasFreshValuesAndKeepsReturnedArrays(string $path, string $decoded)
    {
        $request = new class($path) extends Request {
            public function __construct(private string $path)
            {
                parent::__construct(attributes: ['key' => 'first']);
            }

            public function getPathInfo(): string
            {
                return $this->path;
            }

            public function getHost(): string
            {
                return 'example.test';
            }
        };
        $language = new class extends ExpressionLanguage {
            public array $contexts = [];

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                $this->contexts[] = $values;
                $values['method'] = 'edited';

                return true;
            }
        };
        $matcher = new ExpressionRequestMatcher($language, 'true');
        self::assertTrue($matcher->matches($request));
        $request->attributes->set('key', 'second');
        $request->setMethod('PATCH');
        self::assertTrue($matcher->matches($request));
        $expected = ['request' => $request, 'method' => 'GET', 'path' => $decoded, 'host' => 'example.test', 'ip' => null, 'attributes' => ['key' => 'first']];
        self::assertSame($expected, $language->contexts[0]);
        $expected['method'] = 'PATCH';
        $expected['attributes']['key'] = 'second';
        self::assertSame($expected, $language->contexts[1]);
        $weak = WeakReference::create($request);
        $language->contexts = [];
        unset($request, $expected);
        self::assertNull($weak->get());
    }

    public function testNestedContextsSnapshotTheirOwnGetterResults()
    {
        $language = new class extends ExpressionLanguage {
            public array $contexts = [];

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                $this->contexts[] = [$values['method'], $values['host'], $values['attributes']];

                return true;
            }
        };
        $matcher = new ExpressionRequestMatcher($language, 'true');
        $request = new class($matcher) extends Request {
            public string $verb = 'PUT';

            public function __construct(private ExpressionRequestMatcher $matcher)
            {
                parent::__construct(attributes: ['outer' => 1]);
            }

            public function &getMethod(): string
            {
                return $this->verb;
            }

            public function getHost(): string
            {
                $this->verb = 'DELETE';
                $inner = Request::create('https://inner.test/', 'HEAD');
                $inner->attributes->set('inner', 2);
                $this->matcher->matches($inner);

                return 'outer.test';
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertSame([['HEAD', 'inner.test', ['inner' => 2]], ['PUT', 'outer.test', ['outer' => 1]]], $language->contexts);
    }

    public function testTheContextTemplateStaysEmptyAndTheLegacyReaderWorks()
    {
        $fields = ['request', 'method', 'path', 'host', 'ip', 'attributes'];
        $request = new Request();
        $reader = static fn (Request $current) => ['POST', '/', 'host', null, ['self' => $current]];
        $expected = array_combine($fields, [$request, ...$reader($request)]);
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_matcher_context_shape'));
        $shape = $native ? symfony_rust_matcher_context_shape() : array_fill_keys($fields, null);
        $state = [$request, $reader];
        self::assertSame($expected, $native ? symfony_rust_matcher_context([&$state]) : $expected);
        self::assertSame($expected, $native ? symfony_rust_matcher_context([$request, $reader, $shape]) : $expected);
        self::assertSame(array_fill_keys($fields, null), $shape);
        $shape['request'] = new stdClass();
        self::assertSame($expected, $native ? symfony_rust_matcher_context([$request, $reader, $shape]) : $expected);
    }
}
