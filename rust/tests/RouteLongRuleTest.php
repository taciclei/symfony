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

final class RouteLongRuleTest extends TestCase
{
    #[DataProvider('lengths')]
    public function testExclusiveOutputAndBinaryKeys(int $size)
    {
        $route = new Route('/blog');
        $input = substr(str_repeat("aA\0\xffzZ2_", 1 + intdiv($size, 8)), 0, $size);
        $saved = $input;
        $rules = [$input => $input, 7 => $input];
        $upper = strtoupper($input);
        $lower = strtolower($input);
        $route->setMethods($rules)->setSchemes($rules);
        self::assertSame([$saved => $upper, 7 => $upper], $route->getMethods());
        self::assertSame([$saved => $lower, 7 => $lower], $route->getSchemes());
        self::assertSame($saved, $rules[$saved]);

        $methods = $route->getMethods();
        $schemes = $route->getSchemes();
        self::assertSame('method', [$upper => 'method'][$methods[7]]);
        self::assertSame('scheme', [$lower => 'scheme'][$schemes[7]]);
        $route->setSchemes($methods)->setMethods($schemes);
        self::assertSame($methods, $route->getMethods());
        self::assertSame($schemes, $route->getSchemes());
        self::assertSame($saved, $input);
    }

    public static function lengths(): iterable
    {
        foreach ([31, 32, 33, 63, 64, 65, 200, 255, 256, 257, 1024, 4096, 65536] as $len) {
            yield $len.' bytes' => [$len];
        }
    }

    public function testEveryByteAndTailSurviveRepeatedCalls()
    {
        $route = new Route('/');
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        foreach (['', "\0", 'a', 'Z', "\xfe"] as $tail) {
            $input = $bytes.$tail;
            for ($i = 0; $i < 5; ++$i) {
                self::assertSame([strtoupper($input)], $route->setMethods($input)->getMethods());
                self::assertSame([strtolower($input)], $route->setSchemes($input)->getSchemes());
            }
        }
        self::assertSame(range(0, 255), array_map(ord(...), str_split($bytes)));
    }
}
