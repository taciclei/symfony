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

final class MatcherSingleRuleTest extends TestCase
{
    public static function keys(): iterable
    {
        yield 'packed' => [0];
        yield 'sparse' => [5];
        yield 'negative' => [-1];
        yield 'numeric string' => ['05'];
        yield 'binary' => ["k\0\xff"];
        yield 'empty' => [''];
    }

    #[DataProvider('keys')]
    public function testOneRuleReadsTheCurrentSubject(int|string $key)
    {
        $rules = ['unused' => '^no$', $key => '^ok$'];
        unset($rules['unused']);
        $matcher = new AttributesRequestMatcher($rules);
        $subject = 'ok';
        $request = new Request(attributes: [$key => &$subject]);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));

        foreach ([null, false, 0, [], new stdClass(), "ok\n", 'ok'] as $subject) {
            self::assertSame('ok' === $subject, $matcher->matches($request));
        }
        $request->attributes->remove((string) $key);
        self::assertFalse($matcher->matches($request));
        $request->attributes->set((string) $key, 'ok');
        self::assertTrue($matcher->matches($request));
    }

    public function testMissingSubjectsKeepThePcreErrorUntilTheFirstMatch()
    {
        $matcher = new AttributesRequestMatcher(['item' => '^ok$']);
        $request = new Request();
        $matcher->matches(new Request(attributes: ['item' => 'ok']));
        try {
            preg_match('//u', "\xff");
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
            self::assertFalse($matcher->matches($request));
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
            $request->attributes->set('item', new stdClass());
            self::assertFalse($matcher->matches($request));
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
            $request->attributes->set('item', 'ok');
            self::assertTrue($matcher->matches($request));
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
        } finally {
            preg_match('//', '');
        }
    }

    public function testACompilationWarningCanReplaceTheBagAndEvictThePlan()
    {
        $matcher = new AttributesRequestMatcher(['bad' => '[']);
        $request = new Request();
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings, $request) {
            $warnings[] = [$level, str_contains($message, 'Compilation failed')];
            (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, new ParameterBag(['next' => 'ok']));
            for ($i = 0; $i < 12; ++$i) {
                (new AttributesRequestMatcher(['next' => '^item'.$i.'$']))->matches($request);
            }

            return true;
        });
        try {
            for ($i = 0; $i < 3; ++$i) {
                self::assertFalse($matcher->matches($request));
                $request->attributes->set('bad', 'value');
                self::assertFalse($matcher->matches($request));
                self::assertSame('ok', $request->attributes->get('next'));
            }
            self::assertSame(array_fill(0, 3, [\E_WARNING, true]), $warnings);
        } finally {
            restore_error_handler();
            preg_match('//', '');
        }
    }

    public function testAnOverriddenGetterCanSuspendWhileTheMatcherIsReconstructed()
    {
        $matcher = new AttributesRequestMatcher(['word' => '^first$']);
        $plain = new Request(attributes: ['word' => 'first']);
        self::assertTrue($matcher->matches($plain));
        $request = new Request();
        $bag = new class extends ParameterBag {
            public int $calls = 0;

            public function get(string $key, mixed $default = null): mixed
            {
                ++$this->calls;

                return Fiber::suspend($key);
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $bag);
        $fiber = new Fiber($matcher->matches(...));
        self::assertSame('word', $fiber->start($request));
        $matcher->__construct(['word' => '^second$']);
        self::assertFalse($matcher->matches($plain));
        $fiber->resume('first');
        self::assertTrue($fiber->getReturn());
        self::assertSame(1, $bag->calls);
    }
}
