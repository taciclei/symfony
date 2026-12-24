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

final class MatcherPairLifetimeTest extends TestCase
{
    public static function patterns(): iterable
    {
        yield 'anchored' => ['^article$', 'article'];
        yield 'digits' => ['^\d+$', '007'];
        yield 'cached PCRE' => ['^item_(edit|read)$', 'item_edit'];
        yield 'binary' => ['^a.b$', "a\0b"];
    }

    #[DataProvider('patterns')]
    public function testSecondRuleObservesLiveReferencesAfterAnEarlyExit(string $pattern, string $value)
    {
        $matcher = new AttributesRequestMatcher(['route' => '^show$', 'slug' => $pattern]);
        $route = 'show';
        $slug = $value;
        $request = new Request(attributes: ['slug' => &$slug, 'route' => &$route]);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));
        $route = 'hidden';
        self::assertFalse($matcher->matches($request));
        $slug = 'rejected';
        $route = 'show';
        self::assertFalse($matcher->matches($request));
        $slug = $value;
        self::assertTrue($matcher->matches($request));
        $slug = new stdClass();
        self::assertFalse($matcher->matches($request));
        $request->attributes->replace(['route' => 'show', 'slug' => $value]);
        self::assertTrue($matcher->matches($request));
    }

    public function testCompilationWarningCanDropBothSubjectsAndReenter()
    {
        $matcher = new AttributesRequestMatcher(['first' => '^first$', 'second' => '[']);
        $second = str_repeat('x', 2048);
        $request = new Request(attributes: ['first' => 'first', 'second' => &$second]);
        $calls = 0;
        set_error_handler(static function (int $level, string $message) use (&$calls, &$second, $request) {
            self::assertSame(\E_WARNING, $level);
            self::assertStringContainsString('Compilation failed', $message);
            ++$calls;
            $request->attributes->replace(['next' => 'match']);
            $second = null;
            self::assertTrue((new AttributesRequestMatcher(['next' => '^match$']))->matches($request));

            return true;
        });
        try {
            for ($i = 0; $i < 3; ++$i) {
                self::assertFalse($matcher->matches($request));
                self::assertNull($second);
                self::assertSame(['next' => 'match'], $request->attributes->all());
                $second = str_repeat('z', 2048);
                $request->attributes->replace(['first' => 'first', 'second' => &$second]);
            }
            self::assertSame(3, $calls);
        } finally {
            restore_error_handler();
            preg_match('//', '');
        }
    }

    public function testSwitchingBetweenConcreteAndCustomBagsKeepsVirtualReads()
    {
        $matcher = new AttributesRequestMatcher(['first' => '^a$', 'second' => '^b$']);
        $request = new Request(attributes: ['first' => 'a', 'second' => 'b']);
        $property = new ReflectionProperty(Request::class, 'attributes');
        $original = $request->attributes;
        $custom = new class extends ParameterBag {
            public array $reads = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = $key;

                return 'first' === $key ? 'a' : 'b';
            }
        };
        for ($i = 0; $i < 3; ++$i) {
            self::assertTrue($matcher->matches($request));
            $property->setRawValue($request, $custom);
            self::assertTrue($matcher->matches($request));
            $property->setRawValue($request, $original);
        }
        self::assertSame(['first', 'second', 'first', 'second', 'first', 'second'], $custom->reads);
    }
}
