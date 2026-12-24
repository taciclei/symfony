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
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteGeneratedPathTest extends TestCase
{
    private static function generators(string $template): iterable
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route($template, requirements: ['value' => '(?s:.*)']));
        $context = new RequestContext('/front%20office');
        yield new UrlGenerator($routes, $context);
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context);
    }

    public static function values(): iterable
    {
        yield 'plain' => ['a_B-90.~', 'a_B-90.~'];
        yield 'path delimiters' => ['a@b:c;d,e=f+g!h*i|j', 'a@b:c;d,e=f+g!h*i|j'];
        yield 'query and fragment' => ["?#'\"&", '%3F%23%27%22%26'];
        yield 'upper slash' => ['%2F/%2F', '%2F/%2F'];
        yield 'lower slash' => ['%2f/%252F', '%252f/%25252F'];
        yield 'overlap' => ['%%2F%2F%2%', '%25%2F%2F%252%25'];
        yield 'binary' => ["a\0\xff/?\n", 'a%00%FF/%3F%0A'];
        yield 'utf8' => ['café & thé', 'caf%C3%A9%20%26%20th%C3%A9'];
        yield 'hidden names' => ['.env/.../..x/a..', '.env/.../..x/a..'];
        yield 'multi-block' => [str_repeat('a +/%2F', 1024), str_repeat('a%20+/%2F', 1024)];
    }

    #[DataProvider('values')]
    public function testPathEncoding(string $input, string $encoded)
    {
        foreach (self::generators('/news/{value}') as $generator) {
            $params = ['value' => $input, 'q' => 'A+', '_fragment' => 'B+'];
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('/front%20office/news/'.$encoded.'?q=A%2B#B%2B', $generator->generate('entry', $params));
            }
            self::assertSame($input, $params['value']);
        }
    }

    public function testAllBytesWithDefaultPathMap()
    {
        $map = (new ReflectionClass(UrlGenerator::class))->getDefaultProperties()['decodedChars'];
        foreach (self::generators('/news/{value}') as $generator) {
            for ($byte = 0; $byte <= 255; ++$byte) {
                $value = 'a'.chr($byte).'b';
                $suffix = strtr(rawurlencode($value), $map);
                self::assertSame('/front%20office/news/'.$suffix, $generator->generate('entry', ['value' => $value]));
            }
        }
    }

    public function testOnlyWholeStaticDotSegmentsAreEncoded()
    {
        foreach (self::generators('/./../.../.a//..//./..') as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('/front%20office/%2E/%2E%2E/.../.a//%2E%2E//%2E/%2E%2E', $generator->generate('entry'));
            }
        }
    }

    public function testVariableDotSegmentsStillFailBeforeEncoding()
    {
        foreach (self::generators('/news/{value}') as $generator) {
            foreach (['.', '..', 'a/../b', 'a%2F.%2Fb'] as $value) {
                try {
                    $generator->generate('entry', ['value' => $value]);
                    self::fail('Expected an invalid path segment.');
                } catch (InvalidParameterException $e) {
                    self::assertStringContainsString('must not add', $e->getMessage());
                }
            }
        }
    }

    public function testCompiledPathsWithAndWithoutDeprecationSlot()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news/{value}'));
        $current = (new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes();
        $legacy = $current;
        unset($legacy['entry'][6]);

        foreach ([$current, $legacy] as $compiled) {
            $generator = new CompiledUrlGenerator($compiled, new RequestContext());
            self::assertSame('/news/a%20b', $generator->generate('entry', ['value' => 'a b']));
            self::assertSame('/news/a%3Fb', $generator->generate('entry', ['value' => 'a?b']));
        }
    }

    public function testChangingTheProtectedMapBetweenCalls()
    {
        $map = new ReflectionProperty(UrlGenerator::class, 'decodedChars');
        foreach (self::generators('/news/{value}') as $generator) {
            $original = $map->getValue($generator);
            $params = ['value' => 'a@b+%2F'];
            self::assertSame('/front%20office/news/a@b+%2F', $generator->generate('entry', $params));
            $map->setValue($generator, ['%2F' => '/', '%40' => '~']);
            self::assertSame('/front%20office/news/a~b%2B%252F', $generator->generate('entry', $params));
            $map->setValue($generator, []);
            self::assertSame('/front%20office%2Fnews%2Fa', $generator->generate('entry', ['value' => 'a']));
            $map->setValue($generator, $original);
            self::assertSame('/front%20office/news/a@b+%2F', $generator->generate('entry', $params));
        }
    }
}
