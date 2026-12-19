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
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;

final class MatcherPathReuseTest extends TestCase
{
    private static function matcher(Closure $evaluate): ExpressionRequestMatcher
    {
        return new ExpressionRequestMatcher(new class($evaluate) extends ExpressionLanguage {
            public function __construct(private Closure $callback)
            {
            }

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                return ($this->callback)($values);
            }
        }, 'true');
    }

    public function testOnlyACompleteReadFromTheMatcherEnablesDirectCalls()
    {
        $request = new class extends Request {
            public bool $fail = true;

            public function getHost(): string
            {
                if ($this->fail) {
                    throw new LogicException('Host unavailable.');
                }

                return 'example.test';
            }
        };
        $matcher = self::matcher(static fn (array $values) => 'example.test' === $values['host']);
        $native = extension_loaded('symfony_rust');
        if ($native) {
            symfony_rust_matcher_context([static fn () => ['GET', '/', 'host', null, []]], $request);
            symfony_rust_matcher_reader_modes([], $request);
        }
        self::assertFalse($native && symfony_rust_matcher_direct($request));
        try {
            $matcher->matches($request);
            self::fail('The exception was lost.');
        } catch (LogicException $e) {
            self::assertSame('Host unavailable.', $e->getMessage());
        }
        self::assertFalse($native && symfony_rust_matcher_direct($request));
        $request->fail = false;
        self::assertTrue($matcher->matches($request));
        self::assertSame($native, $native && symfony_rust_matcher_direct(clone $request));
    }

    public function testAlternatingPathsKeepTheirOwnBytesAfterEvictionAndMutation()
    {
        $request = new class extends Request {
            public string $path;

            public function getPathInfo(): string
            {
                return $this->path;
            }
        };
        $seen = [];
        $matcher = self::matcher(static function (array $values) use (&$seen) {
            $seen[] = $values['path'];
            $values['path'][0] = '!';

            return true;
        });

        $expected = [];
        foreach ([0, 1, 243, 244, 245, 4096] as $padding) {
            $prefix = '/'.str_repeat('x', $padding)."\0";
            $a = $prefix.'%00+%2B%aF';
            $b = $prefix.'%00+%2B%aE';
            foreach ([$a, $b, $a, $b, '/%a%gg', '/%25', $a, '/%2520', $b] as $path) {
                $request->path = $path;
                $expected[] = rawurldecode($path);
                self::assertTrue($matcher->matches($request));
                $request->path[0] = '#';
            }
        }
        self::assertSame($expected, $seen);
    }

    public function testSuspendedContextSurvivesTwoReplacements()
    {
        $request = new class extends Request {
            public string $path = '/%41';
            public bool $pause = false;

            public function getPathInfo(): string
            {
                return $this->path;
            }

            public function getHost(): string
            {
                if ($this->pause) {
                    Fiber::suspend();
                }

                return 'example.test';
            }
        };
        $seen = [];
        $matcher = self::matcher(static function (array $values) use (&$seen) {
            $seen[] = $values['path'];

            return true;
        });
        self::assertTrue($matcher->matches($request));
        $other = clone $request;
        $request->pause = true;
        $fiber = new Fiber($matcher->matches(...));
        $fiber->start($request);
        self::assertTrue($fiber->isSuspended());
        foreach (['/%42', '/%43', '/%44'] as $path) {
            $other->path = $path;
            self::assertTrue($matcher->matches($other));
        }
        $fiber->resume();
        self::assertTrue($fiber->getReturn());
        self::assertSame(['/A', '/B', '/C', '/D', '/A'], $seen);
    }

    public function testReferenceGetterAlwaysUsesTheScopedReader()
    {
        $request = new class extends Request {
            public string $path;

            public function &getPathInfo(): string
            {
                return $this->path;
            }

            public function getHost(): string
            {
                $this->path = '/changed';

                return 'example.test';
            }
        };
        $matcher = self::matcher(static fn (array $values) => '/+' === $values['path']);
        for ($i = 0; $i < 3; ++$i) {
            $request->path = '/%2B';
            self::assertTrue($matcher->matches($request));
            self::assertSame('/changed', $request->path);
            self::assertFalse(extension_loaded('symfony_rust') && symfony_rust_matcher_direct($request));
        }
    }
}
