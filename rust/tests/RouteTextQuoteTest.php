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
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCompiler;

final class RouteTextQuoteTest extends TestCase
{
    public static function lengths(): iterable
    {
        foreach ([3, 31, 32, 62, 63, 64, 65, 127, 128, 129, 255, 256, 511, 512, 1024, 4096] as $length) {
            yield 'length '.$length => [$length];
        }
    }

    #[DataProvider('lengths')]
    public function testEveryByteInPathsAndHosts(int $length)
    {
        $prefix = str_repeat('a', $length - 2);
        for ($byte = 0; $byte <= 255; ++$byte) {
            $text = $prefix.chr($byte).'z';
            $route = new Route('/'.$text, host: 'shop.'.$text);
            $compiled = RouteCompiler::compile($route);
            self::assertSame('{^'.preg_quote($route->getPath()).'$}sD', $compiled->getRegex());
            self::assertSame('{^'.preg_quote($route->getHost()).'$}sDi', $compiled->getHostRegex());
            self::assertSame($route->getPath(), $compiled->getStaticPrefix());
        }
    }

    public function testConsecutiveSpecialBytesNextToOptionalVariables()
    {
        $text = '/'.str_repeat("!#$()*+-.:<=>?[]^|\\\0", 40);
        $route = new Route($text.'/{id}', ['id' => null], ['id' => '\d+']);
        $expected = '{^'.preg_quote($text).'(?:/(?P<id>\d+))?$}sD';
        for ($i = 0; $i < 3; ++$i) {
            $compiled = RouteCompiler::compile($route);
            self::assertSame($expected, $compiled->getRegex());
            self::assertSame($text, $compiled->getStaticPrefix());
            self::assertSame(1, preg_match($expected, $text.'/123'));
            self::assertSame(0, preg_match($expected, $text.'/abc'));
        }
    }

    public function testUtf8HostAndPathWithCustomRequirements()
    {
        $path = '/'.str_repeat('café.json+', 48);
        $host = str_repeat('équipe.', 20).'example.org';
        $route = new Route($path.'/{slug}', [], ['slug' => '\p{L}+', 'tenant' => '[a-z]+'], ['utf8' => true], '{tenant}.'.$host);
        for ($i = 0; $i < 3; ++$i) {
            $compiled = RouteCompiler::compile($route);
            self::assertSame('{^'.preg_quote($path).'/(?P<slug>\p{L}+)$}sDu', $compiled->getRegex());
            self::assertSame('{^(?P<tenant>[a-z]+)\.'.preg_quote($host).'$}sDiu', $compiled->getHostRegex());
            self::assertSame(['tenant', 'slug'], $compiled->getVariables());
        }
    }
}
