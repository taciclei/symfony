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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;

final class MatcherExecutionTest extends TestCase
{
    public static function patterns(): iterable
    {
        yield 'named capture' => ['^(?<product>[a-z]+)-\d+$', 'book-123', 'book'];
        yield 'branch' => ['^(ab|cd)+$', 'abcd', 'ac'];
        yield 'newlines' => ['^a.b$', "a\nb", "a\nb\n"];
        yield 'binary' => ['^\xff\x00$', "\xff\0", "\xfe\0"];
        yield 'embedded null' => ["^a\0b$", "a\0b", 'ab'];
        yield 'escaped delimiters' => ['^\{2\}$', '{2}', '2'];
        yield 'empty subject' => ['^$', '', "\n"];
        yield 'lookahead' => ['(?=a)a', 'ba', 'bc'];
        yield 'unicode' => ['(*UTF)^.$', 'é', "\xff"];
        yield 'backreference' => ['^(.)\1$', 'zz', 'zy'];
    }

    #[DataProvider('patterns')]
    public function testTheCurrentSubjectAndPcreStateAreUsedOnEveryHit(string $pattern, string $accept, string $reject)
    {
        $matcher = new AttributesRequestMatcher(['first' => '^value$', 'second' => $pattern]);
        $request = new Request(attributes: ['first' => 'value']);
        foreach ([$accept, $accept, $reject, $accept, $reject] as $value) {
            $request->attributes->set('second', $value);
            $expected = (bool) preg_match('{'.$pattern.'}sD', $value);
            $code = preg_last_error();
            preg_match('//u', "\xff");
            self::assertSame($expected, $matcher->matches($request));
            self::assertSame($code, preg_last_error());
        }
    }

    public function testCompilationWarningsStillComeFromPregMatchAfterSuccess()
    {
        $matcher = new AttributesRequestMatcher(['a' => 'ok', 'b' => '[']);
        $request = new Request(attributes: ['a' => 'ok', 'b' => 'value']);
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings) {
            $warnings[] = [$severity, $message];

            return true;
        });
        try {
            preg_match('{[}sD', 'value');
            $expected = $warnings;
            self::assertCount(1, $expected);
            for ($n = 0; $n < 4; ++$n) {
                $warnings = [];
                self::assertFalse($matcher->matches($request));
                self::assertSame($expected, $warnings);
                self::assertSame(\PREG_INTERNAL_ERROR, preg_last_error());
            }
            $request->attributes->set('a', 'other');
            $warnings = [];
            self::assertFalse($matcher->matches($request));
            self::assertSame([], $warnings);
        } finally {
            restore_error_handler();
        }
    }

    public function testMatchingAfterCacheEvictionAndLocaleChanges()
    {
        $locale = setlocale(\LC_CTYPE, 0);
        $matcher = new AttributesRequestMatcher(['word' => '^\w+$', 'number' => '^\d{3}$']);
        $request = new Request(attributes: ['word' => 'test', 'number' => '012']);

        try {
            foreach (['C', $locale] as $selected) {
                setlocale(\LC_CTYPE, $selected);
                self::assertTrue($matcher->matches($request));
                self::assertTrue($matcher->matches($request));
                for ($i = 0; $i < 5000; ++$i) {
                    preg_match('/^evict'.$i.'$/', 'x');
                }
                self::assertTrue($matcher->matches($request));
                $request->attributes->set('word', "\xe9");
                self::assertSame((bool) preg_match('{^\w+$}sD', "\xe9"), $matcher->matches($request));
                $request->attributes->set('word', 'test');
            }
        } finally {
            setlocale(\LC_CTYPE, $locale);
        }
    }

    public function testBacktrackingLimitsApplyToWarmPatterns()
    {
        $limit = ini_get('pcre.backtrack_limit');
        $pattern = '(*NO_JIT)^(a+)+$';
        $matcher = new AttributesRequestMatcher(['a' => '.', 'b' => $pattern]);
        $request = new Request(attributes: ['a' => 'ok', 'b' => 'aaaaaaaax']);

        try {
            foreach ([100000, 1, 100000, 1] as $current) {
                ini_set('pcre.backtrack_limit', (string) $current);
                $expected = (bool) preg_match('{'.$pattern.'}sD', 'aaaaaaaax');
                $code = preg_last_error();
                self::assertSame($expected, $matcher->matches($request));
                self::assertSame($code, preg_last_error());
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testBoundReadersKeepTheirReceiverAndUseTheCurrentRequest()
    {
        $owner = new class {
            public function read(Request $request): array
            {
                return ['GET', $request->getPathInfo(), 'host', null, ['self' => $this]];
            }
        };
        $reader = $owner->read(...);
        $native = extension_loaded('symfony_rust');
        $fields = ['request', 'method', 'path', 'host', 'ip', 'attributes'];
        $empty = array_fill_keys($fields, null);
        $plan = [$reader, $native ? symfony_rust_matcher_context_shape() : $empty];
        foreach (['/first', '/second'] as $path) {
            $request = Request::create($path);
            $weak = WeakReference::create($request);
            $expected = array_combine($fields, [$request, ...$reader($request)]);
            $values = $native ? symfony_rust_matcher_context($plan, $request) : array_combine($fields, [$request, ...$reader($request)]);
            self::assertSame($expected, $values);
            $values['attributes']['self'] = 'changed';
            self::assertSame($empty, $plan[1]);
            unset($values, $expected, $request);
            self::assertNull($weak->get());
        }
    }

    public function testSuspendedReadersHaveIndependentResults()
    {
        $language = new class extends ExpressionLanguage {
            public array $seen = [];

            public function __construct()
            {
            }

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                $this->seen[] = [$values['method'], $values['path'], $values['attributes']['id']];

                return true;
            }
        };
        $matcher = new ExpressionRequestMatcher($language, 'ignored');
        $outer = new class extends Request {
            public function getMethod(): string
            {
                return 'POST';
            }

            public function getPathInfo(): string
            {
                return Fiber::suspend('paused');
            }
        };
        $outer->attributes->set('id', 1);
        $fiber = new Fiber(static fn () => $matcher->matches($outer));
        self::assertSame('paused', $fiber->start());
        $inner = Request::create('/inner');
        $inner->attributes->set('id', 2);
        self::assertTrue($matcher->matches($inner));
        $fiber->resume('/outer%20path');
        self::assertTrue($fiber->getReturn());
        self::assertSame([['GET', '/inner', 2], ['POST', '/outer path', 1]], $language->seen);
    }
}
