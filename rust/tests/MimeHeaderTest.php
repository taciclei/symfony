<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Encoder\QpEncoder;
use Symfony\Component\Mime\Encoder\QpMimeHeaderEncoder;
use Symfony\Component\Mime\Encoder\Rfc2231Encoder;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;

final class MimeHeaderTest extends TestCase
{
    #[DataProvider('provideTexts')]
    public function testEncoders(string $qp, string $header, string $rfc2231, string $text, string $charset = 'utf-8', int $firstLineOffset = 0, int $maxLineLength = 0, bool $native = true)
    {
        $arguments = [$text, $charset, $firstLineOffset, $maxLineLength];
        self::assertSame($qp, (new QpEncoder())->encodeString(...$arguments));
        self::assertSame($header, (new QpMimeHeaderEncoder())->encodeString(...$arguments));
        self::assertSame($rfc2231, (new Rfc2231Encoder())->encodeString(...$arguments));

        // Both backends count the same assertions.
        $hasRust = \function_exists('symfony_rust_mime_qp');
        self::assertSame($native ? $qp : null, $hasRust ? symfony_rust_mime_qp(...[...$arguments, false]) : ($native ? $qp : null));
        self::assertSame($native ? $header : null, $hasRust ? symfony_rust_mime_qp(...[...$arguments, true]) : ($native ? $header : null));
        self::assertSame($native ? $rfc2231 : null, $hasRust ? symfony_rust_mime_parameter(...$arguments) : ($native ? $rfc2231 : null));
    }

    public static function provideTexts(): iterable
    {
        yield 'empty' => ['', '', '', ''];
        yield 'accents' => ['=C3=A9 a=3D1', '=C3=A9_a=3D1', '%C3%A9%20a%3D1', 'é a=1', 'UTF-8'];
        yield 'spaces before a line end' => ["a=20\r\n=09\r\nb=20", "a_\r\n=09\r\nb_", 'a%20%0D%0A%09%0D%0Ab%20', "a \r\n\t\r\nb "];
        yield 'short lines' => ["abcd=\r\nefgh=\r\nijkl", "abcd\r\nefgh\r\nijkl", "abcd\r\nefgh\r\nijkl", 'abcdefghijkl', 'utf8', 2, 6];
        yield 'no room on the first line' => ["abcd=\r\n=F0=9F=98=80", "abcd\r\n=F0=9F=98=80", "abcd\r\n%F0%9F%98%80", 'abcd😀', 'utf-8', 75, 75];
        yield 'latin charset' => ['=E9', '=E9', '%E9', "\xe9", 'iso-8859-1', 0, 0, false];
        yield 'broken text' => ['a?b', 'a=3Fb', 'a%3Fb', "a\xffb", 'utf-8', 0, 0, false];
    }

    public function testSubclassKeepsItsSafeCharacters()
    {
        $encoder = new class extends QpEncoder {
            protected function initSafeMap(): void
            {
                $this->safeMap[0x61] = 'a';
            }
        };
        self::assertSame('a=62', $encoder->encodeString('ab'));
    }

    #[DataProvider('provideHeaders')]
    public function testHeaders(string $expected, string $value, int $lineLength = 76)
    {
        $header = new UnstructuredHeader('Subject', $value);
        $header->setMaxLineLength($lineLength);
        self::assertSame($expected, $header->toString());
    }

    public static function provideHeaders(): iterable
    {
        yield 'empty' => ['Subject: ', ''];
        yield 'short' => ['Subject: Order  12', 'Order  12'];
        yield 'words' => ["Subject: one\r\n two\r\n\tthree", "one two\tthree", 9];
        yield 'first space' => ["Subject: \r\n one", ' one', 5];
        yield 'long word' => ['Subject: abcdefghi', 'abcdefghi', 10];
        yield 'accents' => ['Subject: a =?utf-8?Q?=C3=A9t=C3=A9?= b', 'a été b'];
        yield 'accents on two lines' => ["Subject: =?utf-8?Q?".str_repeat('=C3=A9', 8)."?=\r\n =?utf-8?Q?=C3=A9=C3=A9?=", str_repeat('é', 10)];
    }

    public function testParametersStayOnTheirLine()
    {
        $header = new ParameterizedHeader('Content-Disposition', 'attachment', ['filename' => 'a long name with spaces.txt', 'size' => null, 'name' => 'é "x"', 'n' => '1']);
        self::assertSame("Content-Disposition: attachment; filename=\"a long name with spaces.txt\";\r\n name*=utf-8''%C3%A9%20%22x%22; n=1", $header->toString());
        self::assertSame('Content-Disposition: attachment', (new ParameterizedHeader('Content-Disposition', 'attachment', ['size' => null]))->toString());
    }

    public function testSubclassKeepsItsTokens()
    {
        $header = new class('X', 'a b') extends UnstructuredHeader {
            protected function toTokens(?string $string = null): array
            {
                return ['c', "\r\n", 'd'];
            }

            protected function tokenNeedsEncoding(string $token): bool
            {
                return true;
            }
        };
        self::assertSame("X: c\r\nd", $header->toString());
        self::assertSame('=?utf-8?Q?a_b?=', $header->getBodyAsString());
    }
}
