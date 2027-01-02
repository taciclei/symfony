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
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\AcceptHeaderItem;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Headers that an application parses itself, and cookies with a date.
 */
final class HttpFormsTest extends TestCase
{
    #[DataProvider('headers')]
    public function testHeader(string $header, array $expected)
    {
        $items = array_map(static fn (AcceptHeaderItem $item) => [$item->getValue(), $item->getQuality(), $item->getIndex(), $item->getAttributes()], AcceptHeader::fromString($header)->all());

        self::assertSame($expected, $items);
    }

    public static function headers(): iterable
    {
        yield 'empty' => ['', []];
        yield 'order' => ['a;q=0.5, b, c;q=0.5', ['b' => ['b', 1.0, 1, []], 'a' => ['a', 0.5, 0, []], 'c' => ['c', 0.5, 2, []]]];
        yield 'duplicate' => ['a, b, a;q=0.3', ['b' => ['b', 1.0, 1, []], 'a' => ['a', 0.3, 2, []]]];
        yield 'attributes' => ['text/html;Level="1, 2";charset=utf-8;Q=0.7', ['text/html;charset=utf-8;level="1, 2"' => ['text/html', 0.7, 0, ['level' => '1, 2', 'charset' => 'utf-8']]]];
        yield 'flag' => ['text/plain;flowed', ['text/plain;flowed=1' => ['text/plain', 1.0, 0, ['flowed' => '1']]]];
        yield 'numbers' => ['1, 01', [1 => ['1', 1.0, 0, []], '01' => ['01', 1.0, 1, []]]];
        yield 'bytes' => ["a\xff;b=\xfe", ["a\xff;b=\xfe" => ["a\xff", 1.0, 0, ['b' => "\xfe"]]]];
        yield 'unusual quality' => ['a;q=.5, b;q=2', ['b' => ['b', 2.0, 1, []], 'a' => ['a', 0.5, 0, []]]];
    }

    #[DataProvider('queries')]
    public function testGet(string $header, string $value, ?string $expected)
    {
        $header = AcceptHeader::fromString($header);
        $item = $header->get($value);

        self::assertSame($expected, $item ? (string) $item : null);
        if (null !== $item) {
            self::assertContains($item, $header->all());
        }
    }

    public static function queries(): iterable
    {
        yield 'exact' => ['a/b;q=0.5, a/*', 'a/b', 'a/b;q=0.5'];
        yield 'most specific' => ['*/*, text/*;q=0.5, text/html;level=1;q=0.1', 'text/html;level=1;charset=x', 'text/html;q=0.1; level=1'];
        yield 'best quality' => ['text/plain;a=1;q=0.5, text/plain;b=1;q=0.8', 'text/plain;a=1;b=1', 'text/plain;q=0.8; b=1'];
        yield 'first' => ['text/plain;a=1, text/plain;b=1', 'text/plain;a=1;b=1', 'text/plain; a=1'];
        yield 'case' => ['TEXT/Plain;a=X', 'text/plain;A=x;b=2', 'TEXT/Plain; a=X'];
        yield 'missing attribute' => ['text/html;level=1', 'text/html', null];
        yield 'wildcard' => ['fr, *;q=0.1', 'en', '*;q=0.1'];
        yield 'none' => ['fr', 'en', null];
        yield 'bytes' => ["\xff", "\xff", "\xff"];
    }

    public function testChangedItems()
    {
        $header = AcceptHeader::fromString('a, b;q=0.5');
        $header->add((new AcceptHeaderItem('*', ['X' => 'Y']))->setIndex(5));

        self::assertSame('*; X=Y', (string) $header->get('c;x=y'));
        self::assertNull($header->get('c'));
        self::assertTrue($header->has('b'));
    }

    public function testSpecialItemKeepsItsMethods()
    {
        $header = AcceptHeader::fromString('a');
        $header->add(new class('x') extends AcceptHeaderItem {
            public function getValue(): string
            {
                return '*';
            }
        });

        self::assertSame('*', $header->get('other')->getValue());
    }

    public function testCookieWithDate()
    {
        foreach ([1900000000 => 'Sun, 17 Mar 2030 17:46:40', 4107542399 => 'Sun, 28 Feb 2100 23:59:59', 4107542400 => 'Mon, 01 Mar 2100 00:00:00'] as $time => $date) {
            do {
                $now = time();
                $line = (string) Cookie::create('id', 'a b', $time);
            } while ($now !== time());

            self::assertSame('id=a%20b; expires='.$date.' GMT; Max-Age='.($time - $now).'; path=/; httponly; samesite=lax', $line);
        }
    }

    public function testPastAndDeletedCookies()
    {
        self::assertSame('id=a; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0; path=/; httponly; samesite=lax', (string) Cookie::create('id', 'a', 1));

        foreach ([null, ''] as $value) {
            do {
                $now = time();
                $line = (string) Cookie::create('id', $value, 1900000000);
            } while ($now !== time());

            self::assertSame('id=deleted; expires='.gmdate('D, d M Y H:i:s', $now - 31536001).' GMT; Max-Age=0; path=/; httponly; samesite=lax', $line);
        }
    }
}
