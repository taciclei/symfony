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
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;

final class XmlDocumentTest extends TestCase
{
    #[DataProvider('provideData')]
    public function testEncode(string $expected, array $data, array $context = [], bool $native = true)
    {
        $expected = '<?xml version="1.0"'.(isset($context['xml_encoding']) ? ' encoding="'.$context['xml_encoding'].'"' : '')."?>\n".$expected."\n";
        self::assertSame($expected, (new XmlEncoder())->encode($data, 'xml', $context));

        // Both backends count the same assertions.
        $result = \function_exists('symfony_rust_xml_encode') ? symfony_rust_xml_encode($data, $context, self::defaults()) : ($native ? $expected : null);
        self::assertSame($native ? $expected : null, $result);
    }

    public static function provideData(): iterable
    {
        yield 'empty' => ['<response/>', []];
        yield 'scalars' => ['<response><a/><b></b><c>1</c><d>0</d><e>-7</e><f>1.5</f><g/><h>INF</h></response>', ['a' => null, 'b' => '', 'c' => true, 'd' => false, 'e' => -7, 'f' => 1.5, 'g' => [], 'h' => \INF]];
        yield 'lists' => ['<response><a>1</a><a>2</a><b><item key="0">1</item><c>2</c></b><item key="5"><item key="0">x</item></item></response>', ['a' => [1, 2], 'b' => [1, 'c' => 2], 5 => ['x']]];
        yield 'attributes' => ['<response id="3" on="1"><a k="&quot;\'&lt;&gt;&amp;">x</a><b k="v"/><c></c></response>', ['@id' => 3, 'a' => ['#' => 'x', '@k' => '"\'<>&'], 'b' => ['@k' => 'v', '#' => null], 'c' => ['#' => ''], '@on' => true]];
        yield 'other names' => ['<response><item key="a b">1</item><item key="1.5">2</item><item key="">3</item><item key="@">4</item><item key="@1">5</item></response>', ['a b' => 1, '1.5' => 2, '' => 3, '@' => 4, '@1' => 5]];
        yield 'sections' => ['<response><a><![CDATA[<b>é</b>]]></a><b><![CDATA[x ]]]]><![CDATA[> y]]></b></response>', ['a' => '<b>é</b>', 'b' => 'x ]]> y']];
        yield 'escaped text' => ['<response><a>&lt;b&gt; &amp; "\'</a></response>', ['a' => '<b> & "\''], ['cdata_wrapping' => false]];
        yield 'references' => ['<response a="&#xE9;"><a>&#xE9;&#x20AC;&#x1F600; '.str_repeat('&#xE0;', 200).'</a></response>', ['@a' => 'é', 'a' => 'é€😀 '.str_repeat('à', 200)]];
        yield 'encoding' => ['<list a="é"><a>é€😀</a></list>', ['@a' => 'é', 'a' => 'é€😀'], ['xml_encoding' => 'UTF-8', 'xml_root_node_name' => 'list']];
        yield 'options' => ['<response yes="yes"><a>no</a><item key="0"/></response>', ['@yes' => true, 'a' => false, 'b' => null, 0 => null], ['xml_boolean_repr' => ['yes', 'no'], 'remove_empty_tags' => true]];

        yield 'names with a prefix' => ['<response><a:b>1</a:b></response>', ['a:b' => 1], [], false];
        yield 'other letters' => ['<response><é>1</é></response>', ['é' => 1], ['xml_encoding' => 'UTF-8'], false];
        yield 'comment' => ['<response><!--x--></response>', ['#comment' => 'x'], [], false];
        yield 'namespace' => ['<response xmlns="http://a"/>', ['@xmlns' => 'http://a'], [], false];
        yield 'iterator' => ['<response><a><item key="0">1</item></a></response>', ['a' => new \ArrayObject([1])], [], false];
        yield 'not a number' => ['<response><a>NAN</a></response>', ['a' => \NAN], [], false];
        yield 'format' => ["<response>\n  <a>1</a>\n</response>", ['a' => 1], ['xml_format_output' => true], false];
        yield 'repeated key' => ['<response><item key="2"/></response>', [['@key' => 2]], [], false];
    }

    #[DataProvider('provideDocuments')]
    public function testDecode(mixed $expected, string $document, array $context = [], bool $native = true)
    {
        $previous = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            simplexml_load_string('<a');
            self::assertNotSame([], libxml_get_errors());
            self::assertSame($expected, (new XmlEncoder())->decode($document, 'xml', $context));
            self::assertSame([], libxml_get_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }

        $result = \function_exists('symfony_rust_xml_decode') ? symfony_rust_xml_decode($document, $context, self::defaults()) : ($native ? $expected : null);
        self::assertSame($native ? $expected : null, $result);
    }

    public static function provideDocuments(): iterable
    {
        yield 'empty' => ['', '<a/>'];
        yield 'text' => [' x ', "<?xml version=\"1.0\"?>\n<a> x </a>\n"];
        yield 'attributes only' => [['@b' => 1, '#' => ''], '<a b="1"/>'];
        yield 'children' => [['b' => ['1', '', '3'], 'c' => ['d' => ' ']], "<a>\n  <b>1</b><c><d> </d></c>\n\t<b/> <b>3</b></a>"];
        yield 'collection' => [['b' => [['c' => ['1']]]], '<a><b><c>1</c></b></a>', ['as_collection' => true]];
        yield 'items' => [[2 => 'x', 'k' => ['@key' => 'k', '@z' => 1, '#' => ''], 'item' => 'y'], '<a><item key="2">x</item><item key="k" z="1"/><item>y</item></a>'];
        yield 'numbers' => [['@a' => 1, '@b' => '01', '@c' => 1.5, '@d' => -3, '@e' => \PHP_INT_MIN, '@f' => 9.2233720368547758E+18, '@g' => 1000.0, '@h' => '0x1A', '@i' => '2026-01-02', '@j' => 5, '@k' => '', '#' => ''], '<a a="1" b="01" c="1.5" d="-3" e="-9223372036854775808" f="9223372036854775808" g="1e3" h="0x1A" i="2026-01-02" j="+5" k=""/>'];
        yield 'numbers without conversion' => [['@a' => '1', '#' => ''], '<a a="1"/>', ['xml_type_cast_attributes' => false]];
        yield 'references' => [['@a' => "<\"\n", 'b' => 'é€ & \''], '<a a="&lt;&quot;&#10;"><b>&#233;&#x20AC; &amp; &apos;</b></a>'];
        yield 'numbers after references' => [['@a' => 'é12345', '@b' => 0.5, '#' => ''], '<a a="&#233;12345" b="&#48;.5"/>'];
        yield 'section' => [['b' => '<c>&amp;'], '<?xml version="1.0" encoding="UTF-8"?><a><b><![CDATA[<c>&amp;]]></b></a>'];
        yield 'many names' => [array_combine(array_map(static fn ($i) => 'n'.$i, range(1, 300)), array_map(static fn ($i) => [(string) $i, 'x'], range(1, 300))), '<a>'.implode('', array_map(static fn ($i) => "<n$i>$i</n$i>", range(1, 300))).implode('', array_map(static fn ($i) => "<n$i>x</n$i>", range(1, 300))).'</a>'];

        yield 'comment' => [['b' => '1'], '<a><!-- c --><b>1</b></a>', [], false];
        yield 'mixed content' => [['#text' => ['x', 'y'], 'b' => '1'], '<a>x<b>1</b>y</a>', [], false];
        yield 'namespace' => [['b' => '1', '@xmlns' => 'http://a'], '<a xmlns="http://a"><b>1</b></a>', [], false];
        yield 'carriage return' => [['b' => "1\n2"], "<a>\r\n<b>1\r\n2</b></a>", [], false];
        yield 'encoding' => [['b' => 'é'], "<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?><a><b>\xE9</b></a>", [], false];
        yield 'spaces in an attribute' => [['@b' => 'x y', '#' => ''], "<a b=\"x\ny\"/>", [], false];
        yield 'forced collection' => [['b' => ['1']], '<a><b>1</b></a>', ['force_collection' => ['b']], false];
    }

    #[DataProvider('provideInvalidDocuments')]
    public function testInvalidDocuments(string $document)
    {
        $this->expectException(NotEncodableValueException::class);
        (new XmlEncoder())->decode($document, 'xml');
    }

    public static function provideInvalidDocuments(): iterable
    {
        foreach ([' ', '<a>', '<a></b>', '<a/><b/>', '<a b="1" b="2"/>', '<a b=1/>', '<a b="<"/>', '<a>&nbsp;</a>', '<a>&</a>', '<a>]]></a>', '<a>&#0;</a>', "<a>\x01</a>", "<a>\xFF</a>", '<a b="1"c="2"/>', '<!DOCTYPE a><a/>', 'x<a/>', '<1/>', '<a>x</a>y'] as $document) {
            yield [$document];
        }
    }

    public function testDeepDocuments()
    {
        $encoder = new XmlEncoder();
        $data = 'x';
        for ($i = 0; $i < 200; ++$i) {
            $data = ['a' => $data];
        }
        self::assertSame($data, $encoder->decode($encoder->encode($data, 'xml'), 'xml'));
    }

    private static function defaults(): array
    {
        return (new \ReflectionProperty(XmlEncoder::class, 'defaultContext'))->getValue(new XmlEncoder());
    }
}
