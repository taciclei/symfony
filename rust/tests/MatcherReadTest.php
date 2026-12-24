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

final class MatcherReadTest extends TestCase
{
    public static function provideRules(): iterable
    {
        yield 'empty literal' => ['^$', '', "\n"];
        yield 'route' => ['^api/v1-product_42$', 'api/v1-product_42', "api/v1-product_42\n"];
        yield 'case' => ['^Test$', 'Test', 'test'];
        yield 'space' => ['^hello world$', 'hello world', 'hello+world'];
        yield 'zero' => ['^0$', '0', '00'];
        yield 'numeric' => ['^\d+$', '007', '7.5'];
        yield 'digit range' => ['^[0-9]+$', '0123', ''];
        yield 'signed' => ['^\d+$', '1', '-1'];
        yield 'non-ASCII' => ['^[0-9]+$', '2', '٢'];
        yield 'long range' => ['^\d+$', str_repeat('5', 129), str_repeat('5', 129).'x'];
        yield 'long literal' => ['^'.str_repeat('a', 129).'$', str_repeat('a', 129), 'a'];
        yield 'dot matches newline' => ['^a.b$', "a\nb", 'ab'];
        yield 'escape' => ['^v\.2$', 'v.2', 'v12'];
        yield 'branch' => ['^(blue|green)$', 'green', 'red'];
        yield 'embedded zero' => ["^a\0b$", "a\0b", 'ab'];
        yield 'prefix' => ['^foo', 'foos', 'barfoo'];
        yield 'substring' => ['item', 'one item', 'date'];
        yield 'binary' => ["^\xff$", "\xff", ''];
    }

    #[DataProvider('provideRules')]
    public function testHotAndAlternatingPlansReadTheCurrentSubject(string $pattern, string $accept, string $reject)
    {
        $matcher = new AttributesRequestMatcher(['item' => $pattern]);
        $other = new AttributesRequestMatcher(['other' => '^other$']);
        $request = new Request(attributes: ['other' => 'other']);
        $virtual = new class(['other' => 'other']) extends ParameterBag {
            public int $calls = 0;

            public function get(string $key, mixed $default = null): mixed
            {
                ++$this->calls;

                return $this->parameters[$key] ?? $default;
            }
        };
        foreach ([$request->attributes, $virtual] as $bag) {
            $request->attributes = $bag;
            foreach ([$accept, $accept, $reject, $accept] as $value) {
                $bag->set('item', $value);
                self::assertTrue($other->matches($request));
                self::assertSame($value === $accept, $matcher->matches($request));
                self::assertSame(\PREG_NO_ERROR, preg_last_error());
            }
            $bag->set('item', 0);
            self::assertFalse($matcher->matches($request));
            $bag->remove('item');
            self::assertFalse($matcher->matches($request));
        }
        self::assertSame(10, $virtual->calls);
    }

    public function testPcreErrorsAndLimitChangesAreObservableOnEveryRead()
    {
        $request = new Request(attributes: ['key' => '123']);
        $matcher = new AttributesRequestMatcher(['key' => '^\d+$']);
        $limit = ini_get('pcre.backtrack_limit');
        try {
            for ($i = 0; $i < 3; ++$i) {
                self::assertTrue($matcher->matches($request));
            }
            foreach (['0', '1', $limit] as $current) {
                ini_set('pcre.backtrack_limit', $current);
                $expected = (bool) preg_match('{^\d+$}sD', '123');
                $error = preg_last_error();
                preg_match('//u', "\xff");
                self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
                self::assertSame($expected, $matcher->matches($request));
                self::assertSame($error, preg_last_error());
                self::assertSame($expected, $matcher->matches($request));
                self::assertSame($error, preg_last_error());
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            preg_match('//', '');
        }
    }

    public function testAlternatingPlansCanBeEvictedWithoutRetainingRequests()
    {
        $rules = [];
        for ($i = 0; $i < 12; ++$i) {
            $rules[] = new AttributesRequestMatcher(['id' => '^p'.$i.'$']);
        }
        foreach ([$rules, array_reverse($rules, true)] as $order) {
            foreach ($order as $i => $matcher) {
                $request = new Request(attributes: ['id' => 'p'.$i]);
                $weak = WeakReference::create($request);
                self::assertTrue($matcher->matches($request));
                self::assertFalse($rules[($i + 1) % 12]->matches($request));
                unset($request);
                self::assertNull($weak->get());
            }
        }
    }

    public function testPlanBudgetAndRuleIdentity()
    {
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_matcher_extend'));
        $request = new Request(attributes: ['k' => '9']);
        $plans = null;
        $sequence = [];
        for ($i = 0; $i < 10; ++$i) {
            $source = ['k' => '^'.$i.'$'];
            $sequence[] = new AttributesRequestMatcher($source);
            if ($native) {
                $plans = symfony_rust_matcher_extend($source, $plans, $request->attributes);
                self::assertSame(9 === $i, symfony_rust_matcher_run($source, $plans, $request));
                self::assertCount(2 * min(8, $i + 1), $plans);
            } else {
                self::assertSame(9 === $i, $sequence[$i]->matches($request));
                self::assertFalse($sequence[$i]->matches(new Request()));
            }
        }
        $pattern = '^9$';
        $referenced = ['k' => &$pattern];
        $live = new AttributesRequestMatcher($referenced);
        self::assertSame($referenced, $source);
        $wide = array_fill(0, 64, '^x$');
        if ($native) {
            self::assertNull(symfony_rust_matcher_run($referenced, $plans, $request));
            self::assertNull(symfony_rust_matcher_extend($referenced, $plans, $request->attributes));
            $widePlans = symfony_rust_matcher_extend($wide, $plans, null);
            self::assertCount(2, $widePlans);
            self::assertNull(symfony_rust_matcher_run($source, $widePlans, $request));
            self::assertNull(symfony_rust_matcher_extend([...$wide, '^y$'], $plans, null));
        } else {
            self::assertTrue($live->matches($request));
            $pattern = '^3$';
            self::assertFalse($live->matches($request));
            self::assertTrue((new AttributesRequestMatcher($wide))->matches(new Request(attributes: array_fill(0, 64, 'x'))));
            self::assertFalse((new AttributesRequestMatcher($wide))->matches($request));
            self::assertFalse($sequence[0]->matches($request));
        }
    }

    public function testCompilationResumesAtTheFirstUncompiledPattern()
    {
        $request = new Request(attributes: ['key' => 'ok', 7 => 'value']);
        $token = bin2hex(random_bytes(6));
        $source = ['key' => '^ok$', 7 => "v(?:\x61lue|\x61lues)-".$token];
        $matcher = new AttributesRequestMatcher($source);
        if (extension_loaded('symfony_rust')) {
            preg_match('//', '');
            $plan = symfony_rust_matcher_extend($source, null, null);
            $remaining = symfony_rust_matcher_run($source, $plan, $request);
            self::assertSame([7 => "{v(?:\x61lue|\x61lues)-".$token.'}sD'], $remaining);
        } else {
            self::assertFalse($matcher->matches($request));
        }
        self::assertFalse($matcher->matches($request));
        $request->attributes->set('7', 'value-'.$token);
        self::assertTrue($matcher->matches($request));
    }

    public function testWarningOnALaterRuleCanReenterWithoutChangingTheOuterPlan()
    {
        $request = new Request(attributes: ['first' => 'yes', 'bad' => 'x', 'last' => 'y']);
        $bad = new AttributesRequestMatcher(['first' => '^yes$', 'bad' => '[', 'last' => '^y$']);
        $valid = new AttributesRequestMatcher(['last' => '^y$']);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings, $request, $valid): bool {
            $warnings[] = [$level, str_contains($message, 'Compilation failed'), $valid->matches($request)];

            return true;
        });
        try {
            for ($i = 0; $i < 5; ++$i) {
                self::assertFalse($bad->matches($request));
            }
            $request->attributes->set('first', 'no');
            self::assertFalse($bad->matches($request));
            self::assertSame(array_fill(0, 5, [\E_WARNING, true, true]), $warnings);
        } finally {
            restore_error_handler();
            preg_match('//', '');
        }
    }

    public function testReferencedSecondRuleStaysLiveAcrossAnEqualCachedPlan()
    {
        $first = new AttributesRequestMatcher(['a' => '^x$', 'b' => '^x$']);
        $pattern = '^x$';
        $second = new AttributesRequestMatcher(['a' => '^x$', 'b' => &$pattern]);
        $request = new Request(attributes: ['a' => 'x', 'b' => 'x']);
        for ($i = 0; $i < 4; ++$i) {
            self::assertTrue($first->matches($request));
        }
        $request->attributes = new class($pattern) extends ParameterBag {
            public function __construct(private string &$pattern)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                if ('a' === $key) {
                    $this->pattern = '^y$';
                }

                return 'x';
            }
        };
        self::assertFalse($second->matches($request));
        self::assertTrue($first->matches($request));
    }

    public static function providePaths(): iterable
    {
        yield 'empty' => [''];
        yield 'plain' => ['/users/42'];
        yield 'spaces' => ['/a%20b+c%2B'];
        yield 'one pass' => ['/%252F%2F'];
        yield 'mixed' => ['/%z%20%%3F%'];
        yield 'truncated' => ['/%F'];
        yield 'binary' => ["/\xff%00%aF%FF\0+"];
        yield 'long' => [str_repeat('%00ab%41/', 2048)];
    }

    #[DataProvider('providePaths')]
    public function testDecodedPathIsFreshAndByteExact(string $path)
    {
        $request = new class extends Request {
            public string $path;

            public function getPathInfo(): string
            {
                return $this->path;
            }
        };
        $language = new class extends ExpressionLanguage {
            public function __construct()
            {
            }

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                return $expression === $values['path'];
            }
        };
        $expected = rawurldecode($path);
        $matcher = new ExpressionRequestMatcher($language, $expected);
        $request->path = $path;
        for ($i = 0; $i < 4; ++$i) {
            self::assertTrue($matcher->matches($request));
            self::assertSame($path, $request->path);
        }
        $request->path .= '!';
        self::assertFalse($matcher->matches($request));
        self::assertSame($expected, extension_loaded('symfony_rust') ? symfony_rust_matcher_decode($path) : rawurldecode($path));
    }
}
