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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;

final class MatcherSubjectTest extends TestCase
{
    public static function provideSubjects(): iterable
    {
        yield 'empty' => ['', '/', true];
        yield 'empty exact' => ['^$', '/', false];
        yield 'prefix' => ['^/items/', '/items/42', true];
        yield 'negative prefix' => ['^items', '/items/', false];
        yield 'suffix' => ['items$', '/foo/items', true];
        yield 'final newline' => ['items$', '/items%0A', false];
        yield 'literal plus' => ['a b', '/a+b', false];
        yield 'encoded space' => ['a b', '/a%20b', true];
        yield 'infix after zero' => ['api', '/v1%00api/items', true];
        yield 'byte case' => ['api', '/API', false];
        yield 'double encoding' => ['^/%2F$', '/%252F', true];
        yield 'malformed' => ['^/%GG.$', '/%GG%FF', true];
        yield 'capturing' => ['^/([a-z]+)/\d+$', '/items/42', true];
        yield 'escaped end' => ['\$', '/a%24b', true];
        yield 'negative alternative' => ['^/a|b$', '/ba', false];
        yield 'long literal' => ['^/'.str_repeat('t', 129).'$', '/'.str_repeat('t', 129), true];
        yield 'long subject' => ['end$', '/'.str_repeat('x%00', 2048).'end', true];
        yield 'large pattern' => [str_repeat('z', 4093), '/'.str_repeat('z', 4093), true];
    }

    #[DataProvider('provideSubjects')]
    public function testPathBytesAreDecodedOnce(string $pattern, string $raw, bool $expected)
    {
        $request = new class($raw) extends Request {
            public int $calls = 0;

            public function __construct(private string $path)
            {
            }

            public function &getPathInfo(): string
            {
                ++$this->calls;

                return $this->path;
            }
        };
        $matcher = new PathRequestMatcher($pattern);
        for ($i = 1; $i <= 3; ++$i) {
            self::assertSame($expected, $matcher->matches($request));
            self::assertSame($i, $request->calls);
        }
    }

    public function testReconstructionDuringTheGetterAffectsOnlyTheNextMatch()
    {
        $matcher = new PathRequestMatcher('^/one$');
        $request = new class($matcher) extends Request {
            public function __construct(private PathRequestMatcher $matcher)
            {
            }

            public function getPathInfo(): string
            {
                $this->matcher->__construct('^/two$');

                return '/%6fne';
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertFalse($matcher->matches($request));
    }

    public function testFiberSuspensionPreservesTheOuterPattern()
    {
        $matcher = new PathRequestMatcher('^/a{2}$');
        $request = new class extends Request {
            public function getPathInfo(): string
            {
                return Fiber::suspend();
            }
        };
        $fiber = new Fiber($matcher->matches(...));
        $fiber->start($request);
        self::assertTrue($fiber->isSuspended());
        foreach (['b', 'c', 'd'] as $letter) {
            $matcher->__construct('^/'.$letter.'{2}$');
            self::assertTrue($matcher->matches(Request::create('/%'.bin2hex($letter).$letter)));
        }
        $fiber->resume('/a%61');
        self::assertTrue($fiber->getReturn());
        self::assertFalse($matcher->matches(Request::create('/aa')));
    }

    public function testPcreStateIsUpdatedWithTheActiveLimits()
    {
        $request = Request::create('/%61pi/items');
        $saved = ini_get('pcre.backtrack_limit');
        try {
            foreach (['^/api/', 'items$', 'api', '^/api/(items|posts)$'] as $pattern) {
                $matcher = new PathRequestMatcher($pattern);
                foreach ([$saved, '0', '1', $saved] as $limit) {
                    ini_set('pcre.backtrack_limit', $limit);
                    $result = (bool) preg_match('{'.$pattern.'}sD', '/api/items');
                    $error = preg_last_error();
                    preg_match('//u', "\xff");
                    self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
                    self::assertSame($result, $matcher->matches($request));
                    self::assertSame($error, preg_last_error());
                    self::assertSame($result, $matcher->matches($request));
                    self::assertSame($error, preg_last_error());
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', $saved);
            preg_match('//', '');
        }
    }

    public function testTheWarningHandlerCanReenterWithTheSameMatcher()
    {
        $matcher = new PathRequestMatcher('[');
        $request = Request::create('/%61');
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings, $matcher, $request) {
            $warnings[] = [$level, $message];
            $matcher->__construct('^/a$');
            self::assertTrue($matcher->matches($request));
            $matcher->__construct('[');

            return true;
        });
        try {
            self::assertFalse($matcher->matches($request));
            self::assertFalse($matcher->matches($request));
        } finally {
            restore_error_handler();
        }
        self::assertCount(2, $warnings);
        self::assertSame($warnings[0], $warnings[1]);
    }
}
