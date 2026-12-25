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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Esi;
use Symfony\Component\HttpKernel\HttpCache\Ssi;

final class SurrogateTagsTest extends TestCase
{
    #[DataProvider('contents')]
    public function testReplacesTags(string $class, string $content, string $expected)
    {
        $response = new Response($content, 200, ['Content-Type' => 'text/html', 'Surrogate-Control' => 'content="ESI/1.0"']);
        $surrogate = new $class();

        self::assertSame($response, $surrogate->process(Request::create('/'), $response));
        self::assertSame($expected, self::normalize($response->getContent()));
        self::assertSame(strtoupper($surrogate->getName()), $response->headers->get('X-Body-Eval'));
        self::assertSame(Ssi::class === $class, $response->headers->has('Surrogate-Control'));
    }

    public static function contents(): iterable
    {
        yield 'no tag' => [Esi::class, 'text', '|text|'];
        yield 'empty' => [Esi::class, '', '||'];
        yield 'all values' => [Esi::class, 'a<esi:include src="/x?a=1&amp;b" alt="/y" onerror="continue" />b', "|a|/x?a=1&amp;b\n/y\n1\nb|"];
        yield 'closing tag' => [Esi::class, '<esi:include src="/x"></esi:include>', "||/x\n\n\n|"];
        yield 'end in a value' => [Esi::class, '<esi:include src="/x" alt="a/>b" />', "||/x\n\n\nb\" />|"];
        yield 'last value' => [Esi::class, '<esi:include src="/x" data-src="/z" onerror="stop"/>', "||/z\n\n\n|"];
        yield 'new line before the values' => [Esi::class, "<esi:include\n src=\"/x\" />", "||/x\n\n\n|"];
        yield 'new line after the values' => [Esi::class, "<esi:include src=\"/x\"\n />", "||/x\n\n\n|"];
        yield 'new line between the values' => [Esi::class, "<esi:include src=\"/x\"\nalt=\"/y\" />", "|<esi:include src=\"/x\"\nalt=\"/y\" />|"];
        yield 'other name' => [Esi::class, '<esi:includes src="/x" />', '|<esi:includes src="/x" />|'];
        yield 'bytes' => [Esi::class, "\xff\0<esi:include src=\"/\xe9\" />", "|\xff\0|/\xe9\n\n\n|"];
        yield 'removed' => [Esi::class, "a<esi:remove>b\nc</esi:remove>d<esi:comment text=\"x\" />e", '|ade|'];
        yield 'remove without an end' => [Esi::class, 'a<esi:remove>b', '|a<esi:remove>b|'];
        yield 'empty comment' => [Esi::class, 'a<esi:comment>b', '|a<esi:comment>b|'];
        yield 'tag made by a removal' => [Esi::class, '<esi<esi:remove></esi:remove>:include src="/x" />', "||/x\n\n\n|"];
        yield 'SSI' => [Ssi::class, 'a<!--#include virtual="/x" -->b', "|a|/x\n\n\nb|"];
        yield 'SSI without spaces' => [Ssi::class, '<!--#include virtual="/x"-->', "||/x\n\n\n|"];
    }

    #[DataProvider('incomplete')]
    public function testRequiresAnAddress(string $class, string $content, string $message)
    {
        $response = new Response($content);

        try {
            (new $class())->process(Request::create('/'), $response);
            self::fail('An exception was expected.');
        } catch (RuntimeException $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame($content, $response->getContent());
        self::assertFalse($response->headers->has('X-Body-Eval'));
    }

    public static function incomplete(): iterable
    {
        yield 'ESI' => [Esi::class, '<esi:include src="/x" /><esi:include alt="/y" />', 'Unable to process an ESI tag without a "src" attribute.'];
        yield 'SSI' => [Ssi::class, '<!--#include file="/x" -->', 'Unable to process an SSI tag without a "virtual" attribute.'];
    }

    private static function normalize(string $content): string
    {
        return str_replace(substr($content, 0, 24), '|', $content);
    }
}
