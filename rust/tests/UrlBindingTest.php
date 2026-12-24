<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class UrlBindingTest extends TestCase
{
    public static function provideDirections(): iterable
    {
        yield 'absolute first' => ['getAbsoluteUrl', 'getRelativePath'];
        yield 'relative first' => ['getRelativePath', 'getAbsoluteUrl'];
    }

    #[DataProvider('provideDirections')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyTheMethodThatReachedThePrefixCheckKeepsItsBinding(string $first, string $second)
    {
        $stack = new RequestStack();
        $helper = new UrlHelper($stack);
        self::assertSame('//first', $helper->$first('//first'));
        self::assertSame('a://b', $helper->$second('a://b'));

        // Only the first method has resolved str_starts_with() at this point.
        function str_starts_with(&$path, $prefix)
        {
            $path = 'override:'.$path;

            return true;
        }

        $another = new UrlHelper($stack);
        foreach ([$another, $helper] as $current) {
            self::assertSame('//next', $current->$first('//next'));
            self::assertSame('override://next', $current->$second('//next'));
            self::assertSame("a\0b://c", $current->$second("a\0b://c"));
        }
    }
}
