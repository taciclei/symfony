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
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteCacheExportTest extends TestCase
{
    public static function values(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'booleans' => [[false, true], '[false, true]'];
        yield 'minimum' => [\PHP_INT_MIN, '-'.\PHP_INT_MAX.'-1'];
        yield 'maximum' => [\PHP_INT_MAX, (string) \PHP_INT_MAX];
        yield 'null byte' => ["a\0b", "'a' . \"\\0\" . 'b'"];
        yield 'escaped' => ["x\\y'z", "'x\\\\y\\'z'"];
        yield 'line break' => ["l\r\nr", "'l\r'.\"\\n\".'r'"];
        yield 'raw bytes' => ["\x80\xff", "'\x80\xff'"];
        yield 'empty' => [[], '[]'];
        yield 'holes' => [[3 => 'x', 2 => 'y', 4 => 'z'], "[3 => 'x', 2 => 'y', 'z']"];
        yield 'negative' => [[-2 => 'x', 0 => 'y'], "[-2 => 'x', 'y']"];
        yield 'mixed' => [['01' => 'a', 0 => 'b', 'name' => true, 1 => 'c'], "['01' => 'a', 'b', 'name' => true, 'c']"];
        yield 'deep' => [[['x' => [null, [], 12]]], "[['x' => [null, [], 12]]]"];
        yield 'float' => [[1.0, -0.5], '[1.0, -0.5]'];
        yield 'long' => [str_repeat('é', 257), "'".str_repeat('é', 257)."'"];
    }

    #[DataProvider('values')]
    public function testCacheBytes(mixed $value, string $expected)
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($expected, CompiledUrlMatcherDumper::export($value));
        }
    }

    public function testReferencesAndCursor()
    {
        $item = 'before';
        $values = ['removed', &$item, 'last'];
        unset($values[0]);
        next($values);
        self::assertSame(2, key($values));
        self::assertSame("[1 => 'before', 'last']", CompiledUrlMatcherDumper::export($values));
        $item = 'after';
        self::assertSame("[1 => 'after', 'last']", CompiledUrlMatcherDumper::export($values));
        self::assertSame(2, key($values));
    }

    public function testNestedObjectRejectionAndRecovery()
    {
        try {
            CompiledUrlMatcherDumper::export(['routes' => [[new stdClass()]]]);
            self::fail('Objects cannot be exported.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Symfony\Component\Routing\Route cannot contain objects, but "stdClass" given.', $e->getMessage());
        }

        self::assertSame("['ok']", CompiledUrlMatcherDumper::export(['ok']));
    }

    public function testBothDumpersUseTheSameLiteral()
    {
        $routes = new RouteCollection();
        $routes->add('item', new Route('/news/{id}', ['title' => "alpha\0beta\nomega"]));
        foreach ([new CompiledUrlMatcherDumper($routes), new CompiledUrlGeneratorDumper($routes)] as $dumper) {
            $cache = $dumper->dump();
            self::assertStringContainsString("'alpha' . \"\\0\" . 'beta'.\"\\n\".'omega'", $cache);
            self::assertSame($cache, $dumper->dump());
        }
    }
}
