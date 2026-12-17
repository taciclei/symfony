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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\TargetedCacheControl;

final class TargetedCacheControlBoundaryTest extends TestCase
{
    #[DataProvider('provideDirectives')]
    public function testReadsLiveFieldLines(array $lines, array $expected): void
    {
        $response = new Response();
        $cache = $response->cacheControl('CDN');
        $response->headers->set('cdn-cache-control', $lines);
        self::assertSame($expected, $cache->all());
        self::assertSame($expected, HeaderUtils::combine(HeaderUtils::split(implode(', ', $lines), ',=')));
        $response->headers->set('CDN_Cache_Control', 'EXTRA=0');
        self::assertTrue($cache->has('Extra'));
        self::assertSame('0', $cache->get('extra'));
        self::assertNull($cache->get('missing'));
        self::assertSame($cache, $cache->set('ExTra', false));
        self::assertFalse($response->headers->has('CDN-Cache-Control'));
    }

    public static function provideDirectives(): iterable
    {
        yield 'empty' => [[], []];
        yield 'flags and whitespace' => [[' , flag ,, foo = bar , '], ['flag' => true, 'foo' => 'bar']];
        yield 'multiple lines' => [['A=1, immutable', 'a=2, x="a,b=c"'], ['a' => '2', 'immutable' => true, 'x' => 'a,b=c']];
        yield 'numeric keys' => [['=x, 01=2, 1=foo, 1, empty=, Zero=0'], ['' => 'x', '01' => '2', 1 => true, 'empty' => '', 'zero' => '0']];
        yield 'quoted spaces' => [['x = "  , ", y = "", z="="'], ['x' => '  , ', 'y' => '', 'z' => '=']];
        yield 'repeated equals' => [['x =a=b, a= = b, "b,c"'], ['x' => 'a=b', 'a' => '= b', 'b,c' => true]];
        yield 'binary' => [["x=\xff\0b, e=\"x\\\"y\""], ['x' => "\xff\0b", 'e' => 'x"y']];
        yield 'long token' => [['x='.str_repeat('a', 8193)], ['x' => str_repeat('a', 8193)]];
    }

    public function testBothPublicWritesAndLastRemovalPassThroughTheBag(): void
    {
        $bag = new class extends ResponseHeaderBag {
            public array $trace = [];
            public array $lines = ['private'];

            public function all(?string $key = null): array
            {
                $this->trace[] = ['all', $key];

                return $this->lines;
            }

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                $this->trace[] = ['set', $key, $values, $replace];
                $this->lines = [$values];
            }

            public function remove(string $key): void
            {
                $this->trace[] = ['remove', $key];
                $this->lines = [];
            }
        };
        $bag->trace = [];
        $bag->lines = ['private'];
        $cache = new TargetedCacheControl($bag, 'Edge');
        self::assertSame($cache, $cache->setPublic()->remove('PUBLIC'));
        self::assertSame([
            ['all', 'Edge-Cache-Control'],
            ['set', 'Edge-Cache-Control', 'private, public', true],
            ['all', 'Edge-Cache-Control'],
            ['set', 'Edge-Cache-Control', 'public', true],
            ['all', 'Edge-Cache-Control'],
            ['remove', 'Edge-Cache-Control'],
        ], $bag->trace);
        $reference = WeakReference::create($bag);
        unset($bag, $cache);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testNameReuseNeverRetainsValuesOrCrossesBagBoundaries(): void
    {
        $first = new ResponseHeaderBag();
        $second = new ResponseHeaderBag();
        foreach (['X_Example', str_repeat('Y', 257), "X_\xff\0"] as $key) {
            $first->set($key, 'one');
            $second->set($key, null);
            self::assertSame(['one'], $first->all($key));
            self::assertSame([null], $second->all($key));
            $first->set($key, 'two', false);
            self::assertSame(['one', 'two'], $first->all($key));
            self::assertSame(['one', 'two'], $first->allPreserveCase()[$key]);
        }
        $first->set('set_cookie', 'sid=value; path=/');
        self::assertCount(1, $first->getCookies());
        $first->set('Cache_Control', 'public, max-age=10');
        self::assertSame('10', $first->getCacheControlDirective('max-age'));
        $first->set('ETag', '"new"');
        self::assertSame('10', $first->getCacheControlDirective('max-age'));
    }

    public function testReferenceAndNonPackedInputsKeepTheirValues(): void
    {
        $value = 'a';
        $parts = [['X', &$value], ['Y', null], ['1', false]];
        $assoc = HeaderUtils::combine($parts);
        $value = 'b';
        self::assertSame(['x' => 'a', 'y' => true, 1 => false], $assoc);
        unset($parts[1]);
        self::assertSame(['x' => 'b', 1 => false], HeaderUtils::combine($parts));
        $values = ['a' => '1', 'b' => '2', 'c' => '3'];
        unset($values['b']);
        self::assertSame('a=1; c=3', HeaderUtils::toString($values, ';'));
        self::assertSame('a="x\\"y\\\\z", b="", c, d="a,b"', HeaderUtils::toString(['a' => 'x"y\\z', 'b' => '', 'c' => true, 'd' => 'a,b'], ','));
        self::assertSame("x=abc\n", HeaderUtils::toString(['x' => "abc\n"], ','));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRenderingCallsTheNamespaceOverride(): void
    {
        require __DIR__.'/Fixtures/TargetedCacheHooks.php';

        self::assertSame('[x=1, flag]', HeaderUtils::toString(['x' => '1', 'flag' => true], ','));
        self::assertSame('[1; y="a+b"]', HeaderUtils::toString([1 => true, 'y' => 'a+b'], ';'));
    }

    public function testRenderedValuesUseTheSameAlphabetAsQuote(): void
    {
        self::assertSame('x="a+b"', HeaderUtils::toString(['x' => 'a+b'], ','));
        for ($byte = 0; $byte < 256; ++$byte) {
            $value = 'a'.chr($byte).'b';
            self::assertSame('x='.HeaderUtils::quote($value), HeaderUtils::toString(['x' => $value], ','), 'Byte '.$byte);
        }
    }

    public function testPcreLimitsAndPreviousErrorsRemainObservable(): void
    {
        $response = new Response();
        $response->headers->set('CDN-Cache-Control', 'foo=bar, x');
        $cache = $response->cacheControl('CDN');
        preg_match('//u', "\xff");
        $previous = preg_last_error();
        $values = $cache->all();
        $current = preg_last_error();
        self::assertSame(\PREG_BAD_UTF8_ERROR, $previous);
        self::assertSame(\PREG_NO_ERROR, $current);
        self::assertSame(['foo' => 'bar', 'x' => true], $values);
        $limit = ini_set('pcre.backtrack_limit', '1');
        try {
            $values = $cache->all();
            $error = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
        self::assertSame([], $values);
        self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);
        self::assertSame(['foo' => 'bar', 'x' => true], $cache->all());
    }

    public function testNativeOperationsDeclineAmbiguousDataAndKeepOwnership(): void
    {
        if (!extension_loaded('symfony_rust')) {
            self::assertFalse(function_exists('symfony_rust_header_utils_directives'));

            return;
        }

        $original = ['public' => true, 1 => 'foo'];
        $updated = symfony_rust_targeted_update($original, '1', false);
        $special = array_map(static fn ($name) => symfony_rust_response_field($name, true), ['ETag', 'Last_Modified', 'expires', 'CACHE_CONTROL', 'Set_Cookie']);
        self::assertSame([
            ['public' => true],
            ['public' => true, 1 => 'foo'],
            ['x' => '2', 'y' => true],
            null, null, null, null,
            [null, null, null, null, null],
        ], [
            $updated,
            $original,
            symfony_rust_header_utils_map([['X', '1'], ['x', '2'], ['Y']]),
            symfony_rust_header_utils_map([new ArrayObject(['X'])]),
            symfony_rust_header_utils_join(['x' => new stdClass()], ','),
            symfony_rust_header_utils_directives('x="unfinished', true),
            symfony_rust_header_utils_directives('x=1=2', false),
            $special,
        ]);
    }
}
