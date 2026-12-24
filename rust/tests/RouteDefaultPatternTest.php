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
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouteCompiler;

final class RouteDefaultPatternTest extends TestCase
{
    public static function suffixes(): iterable
    {
        yield 'last' => ['', '[^/]++', '[^\.]++'];
        yield 'slash' => ['/text', '[^/]++', '[^\./]++'];
        yield 'dot' => ['.json', '[^/\.]++', '[^\.]++'];
        yield 'comma' => [',', '[^/,]++', '[^\.,]++'];
        yield 'semicolon' => [';', '[^/;]++', '[^\.;]++'];
        yield 'colon' => [':', '[^/\:]++', '[^\.\:]++'];
        yield 'dash' => ['-{page}', '[^/\-]++', '[^\.\-]++'];
        yield 'underscore' => ['_', '[^/_]++', '[^\._]++'];
        yield 'tilde' => ['~', '[^/~]++', '[^\.~]++'];
        yield 'plus' => ['+', '[^/\+]++', '[^\.\+]++'];
        yield 'star' => ['*', '[^/\*]++', '[^\.\*]++'];
        yield 'equal' => ['=', '[^/\=]++', '[^\.\=]++'];
        yield 'at' => ['@', '[^/@]++', '[^\.@]++'];
        yield 'pipe' => ['|', '[^/\|]++', '[^\.\|]++'];
        yield 'literal' => ['abc.ext', '[^/]+', '[^\.]+'];
        yield 'adjacent' => ['{page}', '[^/]+', '[^\.]+'];
        yield 'important' => ['{!page}.{ext}', '[^/]+', '[^\.]+'];
        yield 'following' => ['{page}.{ext}', '[^/\.]+', '[^\.]+'];
        yield 'several' => ['{p1}{p_2}-{ext}', '[^/\-]+', '[^\.\-]+'];
        yield 'utf8 variable' => ['{été}/{page}', '[^/]+', '[^\./]+'];
        yield 'utf8 separator' => ['§{page}', '[^/]+', '[^\.]+'];
        yield 'braces' => ['{{page}}.', '[^/]+', '[^\.]+'];
        yield 'empty name' => ['{}.', '[^/]+', '[^\.]+'];
        yield 'null byte' => ["\0.", '[^/]+', '[^\.]+'];
    }

    #[DataProvider('suffixes')]
    public function testPathAndHostRequirements(string $suffix, string $path, string $host)
    {
        $route = new Route('/news/{id}'.$suffix, [], [], ['utf8' => true], '{sub}'.$suffix);
        for ($i = 0; $i < 3; ++$i) {
            $compiled = RouteCompiler::compile($route);
            self::assertSame($path, array_column($compiled->getTokens(), 2, 3)['id']);
            self::assertSame($host, array_column($compiled->getHostTokens(), 2, 3)['sub']);
            self::assertStringContainsString('(?P<id>'.$path.')', $compiled->getRegex());
            self::assertStringContainsString('(?P<sub>'.$host.')', $compiled->getHostRegex());
            self::assertSame([], $route->getRequirements());
        }
    }

    public function testCustomSeparatorsSurviveAlternatingCompilers()
    {
        $custom = new class extends RouteCompiler {
            public const SEPARATORS = '/§';
        };
        $route = new Route('/{page}§{format}', [], [], ['utf8' => true], '{lang}-{code}');

        for ($i = 0; $i < 3; ++$i) {
            $compiled = $custom::compile($route);
            self::assertSame('[^/§]++', array_column($compiled->getTokens(), 2, 3)['page']);
            self::assertSame('[^\.]+', array_column($compiled->getHostTokens(), 2, 3)['lang']);
            $compiled = RouteCompiler::compile($route);
            self::assertSame('[^/]+', array_column($compiled->getTokens(), 2, 3)['page']);
            self::assertSame('[^\.\-]++', array_column($compiled->getHostTokens(), 2, 3)['lang']);
        }
    }

    public function testBinarySuffix()
    {
        $route = new Route("/news/{id}{\xff}-{format}");
        self::assertSame('[^/\-]+', array_column($route->compile()->getTokens(), 2, 3)['id']);
    }

    public function testOptionalFormatRoundTrip()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/{page}.{format}', ['format' => 'html'], [], [], '{lang}.example.org'));
        $context = new RequestContext(host: 'fr.example.org');
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $generator = new UrlGenerator($routes, $context);
        foreach ([new UrlMatcher($routes, $context), new CompiledUrlMatcher($compiled, $context)] as $matcher) {
            foreach (['/news' => 'html', '/news.json' => 'json'] as $url => $format) {
                $attributes = $matcher->match($url);
                self::assertSame('news', $attributes['page']);
                self::assertSame($format, $attributes['format']);
                self::assertSame('fr', $attributes['lang']);
                unset($attributes['_route']);
                self::assertSame($url, $generator->generate('entry', $attributes));
            }
        }
    }
}
