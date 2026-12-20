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

final class RouteCaptureGroupsTest extends TestCase
{
    public static function requirements(): iterable
    {
        yield 'unchanged' => ['\d+', '\d+'];
        yield 'plain' => ['(red|blue)', '(?:red|blue)'];
        yield 'nested' => ['((a)(b))', '(?:(?:a)(?:b))'];
        yield 'adjacent' => ['(a)(b)(c)', '(?:a)(?:b)(?:c)'];
        yield 'named' => ['(?P<a>x)(?<b>y)(?\'c\'z)', '(?:x)(?:y)(?:z)'];
        yield 'nested named' => ['(?<letter>([A-Z])|(?P<digit>\d))', '(?:(?:[A-Z])|(?:\d))'];
        yield 'lookarounds' => ['(?<=a)(?<!b)(?=c)(?!d)(e)', '(?<=a)(?<!b)(?=c)(?!d)(?:e)'];
        yield 'special' => ['(*FAIL)(?>a)(?:b)(?|c)(d)', '(*FAIL)(?>a)(?:b)(?|c)(?:d)'];
        yield 'escaped' => ['\(a\)(b)', '\(a\)(?:b)'];
        yield 'even escapes' => ['\\\\(x)', '\\\\(?:x)'];
        yield 'character class' => ['[(x)]', '[(?:x)]'];
        yield 'trailing pair' => ['()()', '(?:)()'];
        yield 'incomplete' => ['(?<bad(x)', '(?<bad(?:x)'];
        yield 'empty names' => ["(?<>a)(?''b)(c)", "(?<>a)(?''b)(?:c)"];
        yield 'incomplete quote' => ["(?'x(?<a>y)(z)", "(?'x(?:y)(?:z)"];
        yield 'null byte' => ["a\0(b)", "a\0(?:b)"];
        yield 'unicode' => ['(?<fruit>pêche|poire)', '(?:pêche|poire)'];
        yield 'long' => [str_repeat('(ab)(?<name>cd)', 96), str_repeat('(?:ab)(?:cd)', 96)];
    }

    #[DataProvider('requirements')]
    public function testPathAndHostTokens(string $rule, string $expected): void
    {
        $route = new Route('/item/{id}', [], ['id' => $rule, 'sub' => $rule], ['utf8' => true], '{sub}.example.org');
        for ($i = 0; $i < 3; ++$i) {
            $compiled = RouteCompiler::compile($route);
            self::assertSame([$expected], array_column($compiled->getTokens(), 2));
            self::assertSame([$expected], array_column($compiled->getHostTokens(), 2));
            self::assertStringContainsString('(?P<id>'.$expected.')', $compiled->getRegex());
            self::assertStringContainsString('(?P<sub>'.$expected.')', $compiled->getHostRegex());
            self::assertSame(['sub', 'id'], $compiled->getVariables());
            self::assertSame(['id' => $rule, 'sub' => $rule], $route->getRequirements());
        }
    }

    public function testBinaryInput(): void
    {
        $route = new Route('/{id}', [], ['id' => "(?<raw>\xff)(a)"]);
        self::assertSame(["(?:\xff)(?:a)"], array_column($route->compile()->getTokens(), 2));
    }

    public function testMatchAndGenerate(): void
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news/{id}', [], ['id' => '(?<part>ab|cd)-(\d+)', 'lang' => '(?P<code>en|fr)'], [], '{lang}.example.org'));
        $context = new RequestContext(host: 'fr.example.org');
        $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        foreach ([new UrlMatcher($routes, $context), new CompiledUrlMatcher($compiled, $context)] as $matcher) {
            $attributes = $matcher->match('/news/ab-45');
            self::assertSame('entry', $attributes['_route']);
            self::assertSame('fr', $attributes['lang']);
            self::assertSame('ab-45', $attributes['id']);
            self::assertCount(3, $attributes);
            self::assertSame('/news/ab-45', (new UrlGenerator($routes, $context))->generate('entry', ['lang' => 'fr', 'id' => 'ab-45']));
        }
    }
}
