<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;

final class CsvDocumentTest extends TestCase
{
    #[DataProvider('provideData')]
    public function testEncode(string $expected, array $data, array $context = [], bool $native = true)
    {
        self::assertSame($expected, (new CsvEncoder())->encode($data, 'csv', $context));

        // Both backends count the same assertions.
        $result = \function_exists('symfony_rust_csv_encode') ? symfony_rust_csv_encode($data, $context['csv_delimiter'] ?? ',', $context['csv_enclosure'] ?? '"', $context['csv_key_separator'] ?? '.', $context['csv_headers'] ?? [], $context['csv_escape_formulas'] ?? false, $context['output_utf8_bom'] ?? false, $context['csv_end_of_line'] ?? "\n", !($context['no_headers'] ?? false)) : ($native ? $expected : null);
        self::assertSame($native ? $expected : null, $result);
    }

    public static function provideData(): iterable
    {
        yield 'empty' => ["\n\n", []];
        yield 'one row' => ["a,b\n1,x\n", ['a' => 1, 'b' => 'x']];
        yield 'scalars' => ["a,b,c,d,e\n1,0,,-7,0.1\n", [['a' => true, 'b' => false, 'c' => null, 'd' => -7, 'e' => 0.1]]];
        yield 'floats' => ["0,1,2,3,4,5,6\n1.5,-0,1.0E+25,0.3,120,1.0E-5,INF\n", [[1.5, -0.0, 1e25, 0.1 + 0.2, 120.0, 0.00001, \INF]]];
        yield 'enclosures' => ["\"a b\",c\n\"x\"\"y\",\"1,2\"\n\"l1\nl2\",é\n", [['a b' => 'x"y', 'c' => '1,2'], ['a b' => "l1\nl2", 'c' => 'é']]];
        yield 'nested values' => ["a.b,a.c.0,a.c.1,d\n1,2,3,\n,,,4\n", [['a' => ['b' => 1, 'c' => [2, 3]]], ['d' => 4]]];
        yield 'new columns follow the previous one' => ["a,x,c,b\n1,,,2\n3,4,5,\n", [['a' => 1, 'b' => 2], ['a' => 3, 'x' => 4, 'c' => 5]]];
        yield 'numeric keys' => ["5,01,-1\n1,2,3\n", [[5 => 1, '01' => 2, -1 => 3]]];
        yield 'long text with enclosures' => ["a\n\"".str_repeat('x""', 5000)."\"\n", [['a' => str_repeat('x"', 5000)]]];
        yield 'asked headers' => ["c,a,a,b\n,1,2\n", [['a' => 1, 'b' => 2]], ['csv_headers' => ['c', 'a', 'a']]];
        yield 'labels' => ["B,None\n2,\n", [['a' => 1, 'b' => 2]], ['csv_headers' => ['B' => 'b', 'None' => 'c']]];
        yield 'formulas' => ["'=a,b,c\n'-1,'@x,\"'\t\"\n", [['=a' => -1, 'b' => '@x', 'c' => "\t"]], ['csv_escape_formulas' => true]];
        yield 'other options' => ["\xEF\xBB\xBF1;'x''y'\r\n", [['a' => ['b' => 1], 'c' => "x'y"]], ['csv_delimiter' => ';', 'csv_enclosure' => "'", 'csv_key_separator' => '_', 'no_headers' => true, 'csv_end_of_line' => "\r\n", 'output_utf8_bom' => true]];
        yield 'a key hides a nested value' => ["a.b,c\n2,1\n", [['a.b' => 1, 'c' => 1, 'a' => ['b' => 2]]], [], false];
        yield 'objects' => ["a\nText\n", [['a' => new CsvText()]], [], false];
    }

    #[DataProvider('provideDocuments')]
    public function testDecode(array $expected, string $document, array $context = [], bool $native = true)
    {
        self::assertSame($expected, (new CsvEncoder())->decode($document, 'csv', $context));

        // Both backends count the same assertions.
        $result = \function_exists('symfony_rust_csv_decode') ? symfony_rust_csv_decode($document, $context['csv_delimiter'] ?? ',', $context['csv_enclosure'] ?? '"', $context['csv_key_separator'] ?? '.', ($context['no_headers'] ?? false) ? $context['csv_headers'] ?? [] : null) : ($native ? $expected : null);
        self::assertSame($native ? $expected : null, $result);
    }

    public static function provideDocuments(): iterable
    {
        yield 'empty' => [[], ''];
        yield 'headers only' => [[], "a,b\n"];
        yield 'rows' => [[['a' => '1', 'b' => ''], ['a' => 'é', 'b' => 'xy']], "a,b\r\n1,\r\né,xy"];
        yield 'byte order mark' => [[['a' => '1']], "\xEF\xBB\xBF\"a\"\n1\n"];
        yield 'enclosures' => [[['a' => "x\"y\r\nz", 'b' => ' c'], ['a' => 'd"e"', 'b' => '']], "a,b\n \"x\"\"y\r\nz\", c\nd\"e\",\"\"\n"];
        yield 'text after an enclosure' => [[['a' => 'x"y z"', 'b' => '1']], "a,b\n\"x\"\"y\" z\",1\n"];
        yield 'missing enclosure' => [[['a' => '1', 'b' => "x,\n2,3\n"]], "a,b\n1,\"x,\n2,3\n"];
        yield 'nested headers' => [[['a' => ['b' => '1', 'c' => ['2', '3']], 'd' => '4']], "a.b,a.c.0,d,a.c.1\n1,2,4,3\n"];
        yield 'numeric headers' => [[[5 => 'x', '01' => 'y', 2 => 'z']], "5,01,\nx,y,z\n"];
        yield 'integer headers in order' => [[['x', 'y']], "0,1\nx,y\n"];
        yield 'integer limits' => [[[\PHP_INT_MAX => '1', \PHP_INT_MIN => '2', '9223372036854775808' => '3', '-0' => '4']], "9223372036854775807,-9223372036854775808,9223372036854775808,-0\n1,2,3,4\n"];
        yield 'long text with enclosures' => [[['a' => str_repeat('x"', 5000)]], "a\n\"".str_repeat('x""', 5000)."\"\n"];
        yield 'repeated header' => [[['a' => '3', 'b' => '2']], "a,b,a\n1,2,3\n"];
        yield 'uneven rows' => [[['a' => '1'], ['a' => '1', 'b' => '2'], ['a' => '1']], "a,b\n1\n1,2,3\n1\n"];
        yield 'empty lines' => [[['a' => '1', 'b' => '2']], "\n\na,b\n\n1,2\n\n"];
        yield 'empty lines of a single column' => [[['a' => '1'], ['a' => null], ['a' => '2']], "a\n1\n\n2\n"];
        yield 'empty line before a single column' => [[['a'], ['1']], "\na\n1\n", [], false];
        yield 'asked headers' => [[['x' => ['y' => '1'], 1 => '2']], "1;2\n", ['csv_delimiter' => ';', 'no_headers' => true, 'csv_headers' => ['x.y']]];
        yield 'single return' => [[['a' => 'x', 'b' => "y\rz"]], "a,b\nx\r,y\rz\n", [], false];
        yield 'another encoding' => [[['a' => "\xE9"]], "a\n\xE9\n", [], false];
    }

    public function testASingleRecordCanBeReturnedAlone()
    {
        $encoder = new CsvEncoder();
        self::assertSame(['a' => '1'], $encoder->decode("a\n1\n", 'csv', ['as_collection' => false]));
        self::assertSame([['a' => '1'], ['a' => '2']], $encoder->decode("a\n1\n2\n", 'csv', ['as_collection' => false]));
        self::assertSame([], $encoder->decode("a\n", 'csv', ['as_collection' => false]));
    }

    public function testRecordsAreIndependent()
    {
        $records = (new CsvEncoder())->decode("a.b,c\n1,2\n3,4\n", 'csv');
        $records[0]['a']['b'] = 'x';
        $records[0]['c'] = 'y';
        self::assertSame(['a' => ['b' => '3'], 'c' => '4'], $records[1]);
    }

    public function testSharedReferencesKeepTheBehaviorOfPhp()
    {
        $row = ['a' => ['b' => true]];
        self::assertSame("a.b\n1\n", (new CsvEncoder())->encode([&$row], 'csv'));
        self::assertSame(['a.b' => 1], $row);
    }

    public function testNotANumberWarnsLikePhp()
    {
        $warnings = 0;
        set_error_handler(static function () use (&$warnings) { return (bool) ++$warnings; });
        try {
            self::assertSame("a\nNAN\n", (new CsvEncoder())->encode([['a' => \NAN]], 'csv', ['csv_escape_formulas' => true]));
        } finally {
            restore_error_handler();
        }
        self::assertSame(\PHP_VERSION_ID >= 80500 ? 2 : 0, $warnings);
    }

    public function testDeepHeadersAreRefused()
    {
        $this->expectException(NotEncodableValueException::class);
        (new CsvEncoder())->decode(str_repeat('a.', 600)."b\n1\n", 'csv');
    }

    public function testTheMarkNeedsUtf8()
    {
        $this->expectException(UnexpectedValueException::class);
        (new CsvEncoder())->encode([['a' => "\xE9"]], 'csv', ['output_utf8_bom' => true]);
    }
}

final class CsvText
{
    public function __toString(): string
    {
        return 'Text';
    }
}
