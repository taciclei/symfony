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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class HeaderLookupTest extends TestCase
{
    public function testTheWholeNameIsNormalizedAsBytesBeforeNumericConversion()
    {
        foreach ([new HeaderBag(), new ResponseHeaderBag()] as $bag) {
            foreach (['', '_', '_42', '-0', '01', '0', '9223372036854775808', "A\0B_\xff", str_repeat('X', 127).'_', str_repeat('Y', 128).'_', str_repeat('Y_', 1024)] as $key) {
                $name = strtr($key, '_ABCDEFGHIJKLMNOPQRSTUVWXYZ', '-abcdefghijklmnopqrstuvwxyz');
                $bag->set($key, ['first', 'second']);
                self::assertSame(['first', 'second'], $bag->all($name));
                self::assertSame('first', $bag->get($key));
                self::assertTrue($bag->has($name));
                self::assertTrue($bag->contains($key, 'second'));
                self::assertFalse($bag->contains($key, 'Second'));
                $bag->remove($name);
                self::assertFalse($bag->has($key));
            }
        }
    }

    public function testEmptyMissingAndNullHeadersAreDistinct()
    {
        foreach ([new HeaderBag(), new ResponseHeaderBag()] as $bag) {
            self::assertSame([], $bag->all('X-Key'));
            self::assertSame('missing', $bag->get('X-Key', 'missing'));
            self::assertFalse($bag->has('X-Key'));
            $bag->set('X_KEY', []);
            self::assertTrue($bag->has('x-key'));
            self::assertSame('missing', $bag->get('X-Key', 'missing'));
            $bag->set('X-Key', [null, 0, false]);
            self::assertNull($bag->get('X-Key', 'missing'));
            self::assertFalse($bag->contains('X-Key', ''));
            self::assertFalse($bag->contains('X-Key', '0'));
            $bag->set('X-Key', '0', false);
            self::assertTrue($bag->contains('x_key', '0'));
        }
    }

    public function testReferenceChangesAndCopiesRemainVisible()
    {
        $shared = 'a';
        $bag = new HeaderBag(['Flag' => [&$shared, 'b']]);
        $clone = clone $bag;
        $copy = $bag->all('Flag');
        $copy[1] = 'local';
        $shared = "z\0\xff";
        self::assertSame($shared, $bag->get('Flag'));
        self::assertSame([$shared, 'b'], $clone->all('flag'));
        self::assertTrue($bag->contains('Flag', $shared));
        self::assertFalse($bag->contains('Flag', 'local'));
        $bag->replace(['Flag' => 'now']);
        self::assertSame('now', $bag->get('flag'));
        self::assertSame($shared, $clone->get('flag'));
    }

    public function testCookieStringificationRemainsObservableOnFullReadsOnly()
    {
        $bag = new ResponseHeaderBag(['X-Key' => 'value']);
        $cookie = new class('key', 'abc') extends Cookie {
            public int $calls = 0;

            public function __toString(): string
            {
                return 'key='.++$this->calls;
            }
        };
        $bag->setCookie($cookie);
        self::assertSame('value', $bag->get('x-key'));
        self::assertTrue($bag->contains('X-Key', 'value'));
        self::assertSame(['value'], $bag->all('X-Key'));
        self::assertSame(0, $cookie->calls);
        self::assertTrue($bag->has('X-Key'));
        self::assertSame(1, $cookie->calls);
        self::assertSame(['key=2'], $bag->all()['set-cookie']);
        self::assertSame('key=3', $bag->get('SET_COOKIE'));
        self::assertTrue($bag->contains('Set-Cookie', 'key=4'));
        $bag->removeCookie('key');
        self::assertFalse($bag->has('set-cookie'));
        self::assertSame(4, $cookie->calls);
        self::assertSame('plain', (new HeaderBag(['Set-Cookie' => 'plain']))->get('set_cookie'));
    }

    public function testCookieFailureKeepsTheOriginalExceptionAndTheNextReadRecovers()
    {
        $bag = new ResponseHeaderBag(['X-Key' => 'value']);
        $cookie = new class('key', 'abc') extends Cookie {
            public RuntimeException $error;

            public function __toString(): string
            {
                throw $this->error;
            }
        };
        $cookie->error = new RuntimeException('Cookie failed.');
        $bag->setCookie($cookie);
        try {
            $bag->has('X-Key');
            self::fail('Full response reads must stringify cookies.');
        } catch (RuntimeException $error) {
            self::assertSame($cookie->error, $error);
        }
        self::assertSame('value', $bag->get('X-Key'));
        $bag->removeCookie('key');
        self::assertTrue($bag->has('X-Key'));
    }

    public function testLazyMapsAndUninitializedKeysUseOrdinaryAccess()
    {
        $calls = 0;
        $bag = (new ReflectionClass(HeaderBag::class))->newLazyGhost(static function (HeaderBag $bag) use (&$calls) {
            ++$calls;
            $bag->__construct(['X' => 'ready']);
        });
        self::assertSame('ready', $bag->get('X'));
        self::assertSame(['ready'], $bag->all('X'));
        self::assertSame(1, $calls);
        Closure::bind(static function (HeaderBag $bag) {
            unset($bag->headers);
        }, null, HeaderBag::class)($bag);
        self::assertSame([], $bag->all('X'));
        self::assertSame('default', $bag->get('X', 'default'));
        $this->expectException(Error::class);
        $bag->has('X');
    }

    public function testSparseAndAssociativeFieldsKeepTheOffsetWarning()
    {
        $bag = new HeaderBag();
        Closure::bind(static function (HeaderBag $bag) {
            $bag->headers = ['field' => [3 => 'later', 'name' => 'last']];
        }, null, HeaderBag::class)($bag);
        self::assertTrue($bag->contains('Field', 'last'));
        self::assertSame([3 => 'later', 'name' => 'last'], $bag->all('Field'));
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            self::assertNull($bag->get('Field', 'default'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Undefined array key 0']], $warnings);
    }
}
