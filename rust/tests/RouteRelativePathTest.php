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
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteRelativePathTest extends TestCase
{
    #[DataProvider('paths')]
    public function testRelativePath(string $base, string $target, string $expected)
    {
        self::assertSame($expected, UrlGenerator::getRelativePath($base, $target));
        self::assertSame($expected, UrlGenerator::getRelativePath(basePath: $base, targetPath: $target));
    }

    public static function paths(): iterable
    {
        yield 'same bytes' => ["/a/\0", "/a/\0", ''];
        yield 'file changed into directory' => ['/a', '/a/', 'a/'];
        yield 'only leading slash differs' => ['a/', '/a/', './'];
        yield 'empty target' => ['/a/b', '', '../'];
        yield 'empty base' => ['', '/', './'];
        yield 'two empty segments' => ['//a/', '//a///', './//'];
        yield 'preserve dots' => ['/a/b', '/a/../c', '../c'];
        yield 'first colon' => ['x', 'abc:def', './abc:def'];
        yield 'later colon' => ['/x/f', '/y/z:1', '../y/z:1'];
        yield 'space before slash' => ['/x/', '/x/ /a', './ /a'];
        yield 'backslash' => ['/x/', '/x/\\p', './\\p'];
        yield 'embedded null' => ["/a\0b/1", "/a\0c/2", "../a\0c/2"];
        yield 'non UTF-8' => ["/a\xff/1", "/a\xff/\xfe", "\xfe"];
        yield 'escaped slash' => ['/a/b/c', '/a/b%2Fc', '../b%2Fc'];
        yield 'deep' => [str_repeat('/x', 100).'/old', '/y', str_repeat('../', 100).'y'];
    }

    public function testLeadingBytesAndUnrootedPaths()
    {
        foreach (range(0, 255) as $code) {
            $name = chr($code).'item';
            $prefix = $code <= 32 || in_array($name[0], ['/', '\\', ':'], true) ? './' : '';
            self::assertSame($prefix.$name, UrlGenerator::getRelativePath('dir/old', 'dir/'.$name));
        }
    }

    public function testRequestAndRouterHandleUnrootedTargetsIndependently()
    {
        $request = Request::create('/shop/1');
        self::assertSame('shop/2', $request->getRelativeUriForPath('shop/2'));
        self::assertSame('2', UrlGenerator::getRelativePath('/shop/1', 'shop/2'));
        foreach (['/shop/', '/shop/2', '/shop/1', '/shop/file:1', '/shop/gallery/2:1', '/cart/'] as $target) {
            self::assertSame($request->getRelativeUriForPath($target), UrlGenerator::getRelativePath($request->getPathInfo(), $target));
        }
    }

    public function testGenerationFollowsTheLiveContext()
    {
        $routes = new RouteCollection();
        $routes->add('item', new Route('/catalog/{slug}'));
        $context = new RequestContext();
        $generator = new UrlGenerator($routes, $context);
        foreach (['/catalog/first' => './item:42', '/cart/' => '../catalog/item:42', '/catalog/item:42' => ''] as $base => $expected) {
            $context->setPathInfo($base);
            self::assertSame($expected, $generator->generate('item', ['slug' => 'item:42'], UrlGeneratorInterface::RELATIVE_PATH));
        }
    }
}
