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
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponseHeaderBagBoundaryTest extends TestCase
{
    public function testInitializationAndDateRepairKeepVirtualSet()
    {
        $bag = new class extends ResponseHeaderBag {
            public array $frames = [];

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                $this->frames[$key] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                parent::set($key, $values, $replace);
            }
        };
        self::assertSame('no-cache, private', $bag->get('cache-control'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_init', $bag->frames['Date'], true));
        $bag->remove('date');
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_remove', $bag->frames['Date'], true));
        self::assertInstanceOf(DateTimeImmutable::class, $bag->getDate('date'));
    }

    public function testComputedCacheControlKeepsProtectedHooks()
    {
        $bag = new class extends ResponseHeaderBag {
            public array $frames;

            protected function computeCacheControlValue(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::computeCacheControlValue();
            }
        };
        $bag->set('Cache_Control', 's-maxage=42');
        self::assertSame('s-maxage=42', $bag->get('cache-control'));
        self::assertSame('42', $bag->getCacheControlDirective('s-maxage'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_set', $bag->frames, true));
        $bag->addCacheControlDirective('custom', 'a b');
        self::assertSame('custom="a b", s-maxage=42', $bag->get('cache-control'));
    }

    public function testPreservedNamesUseVirtualAllAndKeepNumericKeys()
    {
        $bag = new class(['X_Custom' => 'a', 42 => 'numeric']) extends ResponseHeaderBag {
            public array $frames;

            public function all(?string $key = null): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::all($key);
            }
        };
        $headers = $bag->allPreserveCase();
        self::assertSame(['a'], $headers['X_Custom']);
        self::assertSame(['numeric'], $headers[42]);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_preserve', $bag->frames, true));
    }

    public function testCookieSerializationKeepsVirtualLookupAndKeys()
    {
        $bag = new class extends ResponseHeaderBag {
            public array $frames;

            public function getCookies(string $format = self::COOKIES_FLAT): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return ['named' => new Cookie('a', 'b')];
            }
        };
        self::assertSame(['named' => (string) new Cookie('a', 'b')], $bag->all('SET_COOKIE'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_all', $bag->frames, true));
        self::assertSame([(string) new Cookie('a', 'b')], $bag->all()['set-cookie']);
    }

    public function testInvalidCookieKeepsEarlierWritesAndExceptionType()
    {
        $bag = new ResponseHeaderBag();
        $bag->setCookie(new Cookie('old', 'value'));
        try {
            $bag->set('set-cookie', ['new=value', '=invalid']);
            self::fail('The invalid cookie must throw.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('new', $bag->getCookies()[0]->getName());
            self::assertCount(1, $bag->getCookies());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_set', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testCookieRemovalPrunesOnlyTheRequestedBranch()
    {
        $bag = new ResponseHeaderBag();
        $first = new Cookie('same', 'one', 0, '/one', 'example.test');
        $second = new Cookie('same', 'two', 0, '/two', 'example.test');
        $third = new Cookie('other', 'three');
        $bag->setCookie($first);
        $bag->setCookie($second);
        $bag->setCookie($third);
        $bag->removeCookie('same', '/one', 'example.test');
        self::assertSame([$second, $third], $bag->getCookies());
        $bag->removeCookie('other', null);
        self::assertSame(['example.test' => ['/two' => ['same' => $second]]], $bag->getCookies(ResponseHeaderBag::COOKIES_ARRAY));
        $bag->removeCookie('same', '/two', 'example.test');
        self::assertArrayNotHasKey('Set-Cookie', $bag->allPreserveCase());
    }

    public function testReplaceResetsCookieAndComputedStateBeforeAdding()
    {
        $bag = new class(['Cache-Control' => 'public']) extends ResponseHeaderBag {
            public array $seen;
            public array $frames;

            public function add(array $headers): void
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->seen = [$this->getCookies(), $this->hasCacheControlDirective('public')];
                parent::add($headers);
            }
        };
        $bag->setCookie(new Cookie('old', 'value'));
        $bag->replace(['X-New' => 'value']);
        self::assertSame([[], false], $bag->seen);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_response_replace', $bag->frames, true));
        self::assertSame('no-cache, private', $bag->get('cache-control'));
    }
}
