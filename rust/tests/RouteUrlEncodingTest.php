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

final class RouteUrlEncodingTest extends TestCase
{
    private static function generators(array $defaults = []): iterable
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news', $defaults));
        $context = new RequestContext();
        yield new UrlGenerator($routes, $context);
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context);
    }

    public static function values(): iterable
    {
        yield 'zero' => ['0', '0'];
        yield 'unreserved' => ['alphabet09.~_-', 'alphabet09.~_-'];
        yield 'reserved' => ['?/:@!;,*/', '?/:@!;,*/'];
        yield 'query delimiters' => ['+&=#', '%2B%26%3D%23'];
        yield 'upper slash' => ['%2F', '%2F'];
        yield 'lower slash' => ['%2f', '%252f'];
        yield 'nested escapes' => ['%252F%3F%25252F', '%25252F%253F%2525252F'];
        yield 'overlap' => ['%%2F%2F%2%', '%25%2F%2F%252%25'];
        yield 'binary' => ["a\0\xff/?\n", 'a%00%FF/?%0A'];
        yield 'utf8' => ['café & thé', 'caf%C3%A9%20%26%20th%C3%A9'];
        yield 'multi-block' => [str_repeat('a +/%2F', 1024), str_repeat('a%20%2B/%2F', 1024)];
    }

    #[DataProvider('values')]
    public function testQueryAndFragment(string $input, string $expected)
    {
        foreach (self::generators() as $generator) {
            $params = ['q' => $input, '_fragment' => $input];
            self::assertSame('/news?q='.$expected.'#'.$expected, $generator->generate('entry', $params));
            self::assertSame('/news#'.$expected, $generator->generate('entry', ['_fragment' => $input]));
            self::assertSame('/news?q='.$expected, $generator->generate('entry', ['q' => $input]));
            self::assertSame('/news?q='.$expected.'#'.$expected, $generator->generate('entry', $params));
            self::assertSame($input, $params['q']);
        }
    }

    public function testEveryByte()
    {
        $escaped = [
            '%2F' => '/', '%252F' => '%2F', '%3F' => '?', '%40' => '@', '%3A' => ':',
            '%21' => '!', '%3B' => ';', '%2C' => ',', '%2A' => '*',
        ];
        foreach (self::generators() as $generator) {
            for ($i = 0; $i <= 255; ++$i) {
                $input = chr($i);
                $part = strtr(rawurlencode($input), $escaped);
                self::assertSame('/news?key='.$part.'#'.$part, $generator->generate('entry', ['key' => $input, '_fragment' => $input]));
            }
        }
    }

    public function testDefaultsAndNestedParameters()
    {
        $defaults = ['_query' => ['lang' => 'fr', 'extra' => ['a', 'b']], '_fragment' => 'view 1'];
        foreach (self::generators($defaults) as $generator) {
            self::assertSame('/news?lang=fr&extra%5B0%5D=a&extra%5B1%5D=b#view%201', $generator->generate('entry'));
            self::assertSame('/news?lang=fr&extra%5B%3D%5D=%2Bx#view%201', $generator->generate('entry', ['_query' => ['extra' => ['=' => '+x']]]));
            self::assertSame('/news?lang=nl', $generator->generate('entry', ['_query' => ['lang' => 'nl', 'extra' => null], '_fragment' => '']));
        }
    }

    public function testNonStringFragmentsKeepPhpConversions()
    {
        foreach (self::generators() as $generator) {
            self::assertSame('/news#0', $generator->generate('entry', ['_fragment' => 0]));
            self::assertSame('/news#1', $generator->generate('entry', ['_fragment' => true]));
            self::assertSame('/news#', $generator->generate('entry', ['_fragment' => false]));
            self::assertSame('/news', $generator->generate('entry', ['_fragment' => '']));
            try {
                $generator->generate('entry', ['_fragment' => ['wrong']]);
                self::fail('An array fragment must fail.');
            } catch (TypeError $e) {
                self::assertStringContainsString('rawurlencode', $e->getMessage());
            }
        }
    }

    public function testScalarSelectionDoesNotHideObjectsOrReferences()
    {
        foreach (self::generators() as $generator) {
            $value = 'a + b';
            $params = ["\xff" => 1, 'ref' => &$value, 'on' => true, 'unset' => null];
            self::assertSame('/news?%FF=1&ref=a%20%2B%20b&on=1', $generator->generate('entry', $params));
            $value = 'x/y';
            self::assertSame('/news?%FF=1&ref=x/y&on=1', $generator->generate('entry', $params));
            self::assertSame('x/y', $params['ref']);

            $obj = new stdClass();
            $obj->part = 'one/two';
            $params = ["\xff" => 1, 'tree' => ['child' => $obj]];
            self::assertSame('/news?%FF=1&tree%5Bchild%5D%5Bpart%5D=one/two', $generator->generate('entry', $params));
            self::assertSame($obj, $params['tree']['child']);
            $obj->self = $obj;
            try {
                $generator->generate('entry', $params);
                self::fail('Recursive objects must be rejected.');
            } catch (InvalidParameterException $e) {
                self::assertStringContainsString('circular reference', $e->getMessage());
            } finally {
                unset($obj->self);
            }
        }
    }

    public function testStringableConversionOccursOnce()
    {
        $calls = [];
        foreach (self::generators() as $generator) {
            $value = new class($calls) implements Stringable {
                public function __construct(private array &$calls)
                {
                }

                public function __toString(): string
                {
                    $this->calls[] = 'cast';

                    return 'a + b';
                }
            };
            self::assertSame('/news#a%20%2B%20b', $generator->generate('entry', ['_fragment' => $value]));
        }
        self::assertSame(['cast', 'cast'], $calls);
    }
}
